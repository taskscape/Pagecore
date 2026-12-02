using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Security.Cryptography;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace PagecoreDeployer;

/// <summary>
/// Decides what "the engine" is. Two jobs: recognise whether a chosen folder is
/// a Pagecore engine (or a repository/site whose <c>cms</c> folder is one), and
/// list exactly which of its files belong in an engine upload.
///
/// The file list is an allow list, not a skip list. A skip list only holds while
/// nobody puts anything new next to the engine; pointing the app at a repository
/// root with a skip list means shipping <c>.git</c>, <c>node_modules</c> and the
/// test output to the live site. What ships is the same set the release build
/// takes from <c>cms</c>: the engine's own PHP, its assets, its vendored lib and
/// its modules — nothing else, whatever else happens to be in the folder.
/// </summary>
public static class EngineLayout
{
    // Runtime files required for a checkout or installed copy that has no
    // release manifest. Keep this in step with the PHP entry points and assets.
    internal static IReadOnlyList<string> RequiredFiles { get; } = Array.AsReadOnly(new[]
    {
        ".htaccess", "engine.php", "runtime.php", "admin-view.php", "api-registry.php", "api.php",
        "audit.php", "auth.php", "config-schema.php", "content.php", "login.php", "media-file.php",
        "media.php", "request-guard.php", "statistics-read.php", "statistics.php", "transport.php",
        "update-cli.php", "update-cron.php", "update-service.php", "update.php",
        "assets/admin-client.js", "assets/admin.css", "assets/dialog.js", "assets/editor-state.js",
        "assets/editor-view.js", "assets/editor.css", "assets/editor.js", "assets/statistics.js", "assets/tokens.css",
        "lib/Parsedown.php", "lib/Parsedown.version.json",
        "modules/content-cache.php", "modules/content-policy.php", "modules/front-matter.php", "modules/input.php",
        "modules/json-policy.php", "modules/markdown.php", "modules/media-references.php", "modules/operational-boundary.php",
        "modules/path-policy.php", "modules/routes.php", "modules/session-context.php", "modules/slug-policy.php",
        "modules/statistics-integration.php", "modules/statistics.php", "modules/template-discovery.php", "modules/time-policy.php",
        "modules/update-archive.php", "modules/update-files.php", "modules/update-installer.php", "modules/update-policy.php",
        "modules/update-recovery.php", "modules/update-state.php", "modules/update-transport.php"
    });

    // The only sub-folders of the engine that are uploaded, and the only kinds
    // of file taken from them or from the engine root.
    private static readonly HashSet<string> UploadDirs =
        new(StringComparer.OrdinalIgnoreCase) { "assets", "lib", "modules" };

    private static readonly HashSet<string> UploadExtensions =
        new(StringComparer.OrdinalIgnoreCase) { ".php", ".css", ".js", ".json", ".md" };

    // Extensionless names that are still part of the engine.
    private static readonly HashSet<string> UploadNames =
        new(StringComparer.OrdinalIgnoreCase) { ".htaccess" };

    // The live config belongs to the host, never to a build.
    private static readonly HashSet<string> NeverUpload =
        new(StringComparer.OrdinalIgnoreCase) { "config.php" };

    public sealed class Plan
    {
        public required string Root { get; init; }
        public string? Version { get; init; }

        /// <summary>True when the user chose a repository or site root and the
        /// engine was found in its <c>cms</c> folder.</summary>
        public bool Redirected { get; init; }

        public List<(string Absolute, string Relative)> Files { get; } = new();

        /// <summary>Top-level entries of the engine folder left behind, for the log.</summary>
        public List<string> Skipped { get; } = new();
    }

    // ---- recognition ------------------------------------------------------

    /// <summary>
    /// Resolves the folder the user picked to an engine folder and lists what
    /// would be uploaded from it. Throws with a message that names the folder
    /// checked and what was missing, so a wrong pick is obvious before anything
    /// touches the network.
    /// </summary>
    public static Plan Resolve(string selected)
    {
        if (string.IsNullOrWhiteSpace(selected))
            throw new Exception("Choose the local engine folder.");

        string root = Path.GetFullPath(selected.Trim());
        if (!Directory.Exists(root))
            throw new DirectoryNotFoundException($"The local engine folder does not exist:\n{root}");

        if (IsEngine(root, out _))
            return BuildPlan(root, redirected: false);

        // A repository root or a site root is a reasonable thing to pick. In a
        // repository the engine is cms/; in a site it is inside the document
        // root. Accept either and say which one was used.
        foreach (string nested in NestedCandidates(root))
            if (Directory.Exists(nested) && IsEngine(nested, out _))
                return BuildPlan(nested, redirected: true);

        throw new InvalidOperationException(Explain(root));
    }

    private static bool IsEngine(string dir, out List<string> missing)
    {
        missing = new List<string>();
        foreach (string file in RequiredFiles)
            if (!File.Exists(Path.Combine(dir, file))) missing.Add(file);

        // engine.php carries the version constant; a file of that name without
        // it is not the Pagecore engine.
        if (missing.Count == 0 && ReadVersion(dir) == null)
            missing.Add("PAGECORE_VERSION in engine.php");

        return missing.Count == 0;
    }

    private static IEnumerable<string> NestedCandidates(string root)
    {
        yield return Path.Combine(root, "cms");
        yield return Path.Combine(root, SiteLayout.PublicDir, "cms");
    }

    private static string Explain(string root)
    {
        IsEngine(root, out var missingHere);

        var lines = new List<string>
        {
            $"{root}",
            "is not a Pagecore engine folder.",
            "",
            "Point \"Local engine\" at the engine itself — the cms folder of a",
            "Pagecore repository or site, for example:",
            "    C:\\Projects\\Pagecore\\cms",
            "    C:\\Projects\\Pagecore\\terapiawypalenia\\public_html\\cms",
            "",
            $"Missing here: {string.Join(", ", missingHere.Take(6))}"
        };

        foreach (string nested in NestedCandidates(root).Where(Directory.Exists))
        {
            IsEngine(nested, out var missingNested);
            lines.Add($"Missing in {nested}: {string.Join(", ", missingNested.Take(6))}");
        }

        return string.Join(Environment.NewLine, lines);
    }

    /// <summary>The PAGECORE_VERSION the engine folder declares, or null.</summary>
    public static string? ReadVersion(string engineRoot)
    {
        string enginePhp = Path.Combine(engineRoot, "engine.php");
        if (!File.Exists(enginePhp)) return null;
        try
        {
            var match = Regex.Match(File.ReadAllText(enginePhp), @"PAGECORE_VERSION'\s*,\s*'([^']+)'");
            return match.Success ? match.Groups[1].Value : null;
        }
        catch
        {
            return null;
        }
    }

    // ---- file selection ---------------------------------------------------

    private static Plan BuildPlan(string root, bool redirected)
    {
        var plan = new Plan { Root = root, Version = ReadVersion(root), Redirected = redirected };

        foreach (string file in Directory.EnumerateFiles(root).OrderBy(f => f, StringComparer.OrdinalIgnoreCase))
        {
            string name = Path.GetFileName(file);
            if (IsUploadableFile(name)) plan.Files.Add((file, name));
            else plan.Skipped.Add(name);
        }

        foreach (string dir in Directory.EnumerateDirectories(root).OrderBy(d => d, StringComparer.OrdinalIgnoreCase))
        {
            string name = Path.GetFileName(dir);
            if (!UploadDirs.Contains(name)) { plan.Skipped.Add(name + "/"); continue; }

            foreach (string file in Directory.EnumerateFiles(dir, "*", SearchOption.AllDirectories)
                                             .OrderBy(f => f, StringComparer.OrdinalIgnoreCase))
            {
                string rel = Path.GetRelativePath(root, file).Replace('\\', '/');
                if (IsUploadableFile(Path.GetFileName(file))) plan.Files.Add((file, rel));
                else plan.Skipped.Add(rel);
            }
        }

        VerifyFiles(plan, plan.Files);
        return plan;
    }

    /// <summary>Verify every planned byte before creating remote deployment state.</summary>
    internal static Dictionary<string, byte[]> VerifyFiles(Plan plan, IReadOnlyList<(string Absolute, string Relative)> files)
    {
        var paths = files.ToDictionary(file => file.Relative, file => file.Absolute, StringComparer.Ordinal);
        foreach (string required in RequiredFiles)
            if (!paths.ContainsKey(required)) throw new InvalidOperationException($"The local engine is missing {required}.");

        Dictionary<string, string>? release = ReadReleaseManifest(plan);
        if (release is not null)
        {
            foreach (string required in release.Keys)
                if (!paths.ContainsKey(required)) throw new InvalidOperationException($"The local engine is missing {required} from its release manifest.");
        }

        var fingerprints = new Dictionary<string, byte[]>(StringComparer.Ordinal);
        foreach (var (relative, absolute) in paths)
        {
            if (!File.Exists(absolute)) throw new InvalidOperationException($"The local engine is missing {relative}.");
            using var stream = File.OpenRead(absolute);
            byte[] fingerprint = SHA256.HashData(stream);
            if (release is not null && (!release.TryGetValue(relative, out string? expected)
                || !string.Equals(Convert.ToHexString(fingerprint), expected, StringComparison.OrdinalIgnoreCase)))
                throw new InvalidOperationException($"The local engine file {relative} does not match its release manifest.");
            fingerprints.Add(relative, fingerprint);
        }
        return fingerprints;
    }

    private static Dictionary<string, string>? ReadReleaseManifest(Plan plan)
    {
        string? parent = Path.GetDirectoryName(plan.Root);
        if (parent is null || !File.Exists(Path.Combine(parent, "VERSION"))) return null;
        string manifest = Path.Combine(parent, "manifest.json");
        if (!File.Exists(manifest)) return null;

        using var document = JsonDocument.Parse(File.ReadAllText(manifest));
        JsonElement release = document.RootElement;
        if (release.GetProperty("schema").GetInt32() != 1 || release.GetProperty("version").GetString() != plan.Version)
            throw new InvalidOperationException("The local release manifest does not describe this engine version.");

        var files = new Dictionary<string, string>(StringComparer.Ordinal);
        foreach (JsonElement entry in release.GetProperty("files").EnumerateArray())
        {
            string path = entry.GetProperty("path").GetString() ?? "";
            if (!path.StartsWith("cms/", StringComparison.Ordinal)) continue;
            string checksum = entry.GetProperty("sha256").GetString() ?? "";
            if (!files.TryAdd(path[4..], checksum)) throw new InvalidOperationException($"The release manifest repeats {path}.");
        }
        return files;
    }

    private static bool IsUploadableFile(string name)
    {
        if (NeverUpload.Contains(name)) return false;
        if (UploadNames.Contains(name)) return true;
        if (name.StartsWith(".", StringComparison.Ordinal)) return false;
        return UploadExtensions.Contains(Path.GetExtension(name));
    }
}
