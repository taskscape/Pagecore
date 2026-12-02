using System.IO;
using System.Security.Cryptography;

namespace PagecoreDeployer;

internal interface IEngineRemote
{
    HashSet<string> List(string directory);
    void CreateDirectory(string directory);
    void RemoveDirectory(string directory);
    void Upload(string localPath, string remotePath);
    void Download(string remotePath, string localPath);
    void Rename(params (string Source, string Target)[] moves);
}

internal static class EngineDeployment
{
    public static void Publish(EngineLayout.Plan plan, string remoteWebsite, string privateRoot,
        IEngineRemote remote, Action<string> log)
    {
        string live = remoteWebsite + "/cms";
        string deploymentLock = privateRoot + "/engine-deploy.lock";
        string id = Guid.NewGuid().ToString("N");
        string staged = privateRoot + "/engine-stage-" + id;
        string previous = privateRoot + "/engine-rollback-" + id;
        // Confirm both parents are accessible before creating any remote state.
        bool replacing = remote.List(remoteWebsite).Contains("cms");
        if (remote.List(privateRoot).Contains("engine-deploy.lock"))
            throw new InvalidOperationException($"An engine deployment is active or needs recovery at {deploymentLock}.");
        remote.CreateDirectory(deploymentLock);

        DirectoryInfo? scratch = null;
        bool releaseLock = true;
        try
        {
            scratch = Directory.CreateTempSubdirectory("pagecore-engine-");
            string readback = Path.Combine(scratch.FullName, "readback");
            var files = plan.Files.ToList();
            byte[]? configHash = null;
            if (replacing && remote.List(live).Contains("config.php"))
            {
                string config = Path.Combine(scratch.FullName, "preserved-config.php");
                remote.Download(live + "/config.php", config);
                configHash = Fingerprint(config);
                files.Add((config, "config.php"));
            }

            log($"Staging the engine in {staged}.");
            if (replacing) log($"Previous engine recovery path: {previous}.");
            foreach (var (absolute, relative) in files)
            {
                string destination = staged + "/" + relative;
                remote.Upload(absolute, destination);
                Verify(remote, destination, Fingerprint(absolute), readback);
                log($"  Verified {relative}");
            }

            if (remote.List(remoteWebsite).Contains("cms") != replacing)
                throw new IOException("The live engine path changed while staging. Retry with the current installation.");
            if (replacing && remote.List(live).Contains("config.php") != (configHash is not null))
                throw new IOException("The live configuration changed while staging. Retry with the current configuration.");
            if (configHash is not null) Verify(remote, live + "/config.php", configHash, readback);

            releaseLock = false;
            try
            {
                // Send both upgrade moves over one connection to minimize the gap.
                if (replacing) remote.Rename((live, previous), (staged, live));
                else remote.Rename((staged, live));
            }
            catch (Exception error)
            {
                var privateEntries = remote.List(privateRoot);
                bool hasLive = remote.List(remoteWebsite).Contains("cms");
                bool hasPrevious = privateEntries.Contains(Path.GetFileName(previous));
                bool hasStage = privateEntries.Contains(Path.GetFileName(staged));

                if (!hasPrevious && hasLive == replacing && hasStage)
                {
                    releaseLock = true;
                    throw new InvalidOperationException(replacing
                        ? "The server could not retire the live engine. The previous engine is still live."
                        : "The server could not install the staged engine.", error);
                }
                if (replacing && hasPrevious && !hasLive && hasStage)
                {
                    remote.Rename((previous, live));
                    releaseLock = true;
                    throw new InvalidOperationException("The server could not activate the staged engine. The previous engine was restored.", error);
                }
                if (hasPrevious != replacing || !hasLive || hasStage) throw;
                // The activation completed before the response was lost. Verify the live tree below.
            }

            try
            {
                var liveFiles = remote.List(live);
                if (!liveFiles.Contains("engine.php"))
                    throw new IOException("The activated engine is missing engine.php.");
                var engine = plan.Files.Single(file => file.Relative.Equals("engine.php", StringComparison.OrdinalIgnoreCase));
                Verify(remote, live + "/engine.php", Fingerprint(engine.Absolute), readback);
            }
            catch (Exception error)
            {
                if (replacing) remote.Rename((live, staged), (previous, live));
                else remote.Rename((live, staged));
                releaseLock = true;
                throw new InvalidOperationException(replacing
                    ? "The activated engine could not be verified. The previous engine was restored."
                    : "The activated engine could not be verified. The new engine was returned to private staging.", error);
            }

            releaseLock = true;
            log($"Activated PageCore {plan.Version}.");
            if (replacing) log($"The previous engine is retained in {previous}.");
        }
        catch (Exception error)
        {
            string paths = replacing ? $"{live}, {staged} and {previous}" : $"{live} and {staged}";
            string recovery = releaseLock
                ? $" Any staged files remain in {staged}."
                : $" Check {paths} before removing {deploymentLock}.";
            throw new InvalidOperationException(error.Message + recovery, error);
        }
        finally
        {
            if (scratch is not null)
            {
                try { scratch.Delete(recursive: true); }
                catch (IOException) { log($"Could not remove the temporary deployment directory {scratch.FullName}."); }
                catch (UnauthorizedAccessException) { log($"Could not remove the temporary deployment directory {scratch.FullName}."); }
            }
            if (releaseLock)
            {
                try { remote.RemoveDirectory(deploymentLock); }
                catch (Exception error) { log($"Could not remove {deploymentLock}: {error.Message}"); }
            }
        }
    }

    private static byte[] Fingerprint(string file)
    {
        using var stream = File.OpenRead(file);
        return SHA256.HashData(stream);
    }

    private static void Verify(IEngineRemote remote, string path, byte[] expected, string readback)
    {
        File.Delete(readback);
        remote.Download(path, readback);
        if (!Fingerprint(readback).AsSpan().SequenceEqual(expected))
            throw new IOException($"The remote file did not match the verified bytes: {path}.");
    }
}
