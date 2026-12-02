using PagecoreDeployer;

const string publicRoot = "/site/public_html";
const string privateRoot = "/site/pagecore-private";
const string live = publicRoot + "/cms";

Run("first install promotes a complete tree in one rename", remote =>
{
    Publish(remote);
    Require(remote.Read(live + "/engine.php") == "new engine", "The first install did not activate.");
    Require(remote.Read(live + "/modules/module.php") == "new module", "The first install missed a module.");
    Require(remote.Moves == 1, "The first install attempted to move an existing engine.");
    Require(remote.List(privateRoot).Count == 0, "The first install left a backup or lock.");
}, withEngine: false);

Run("first install verification failure returns the tree to private staging", remote =>
{
    remote.CorruptActivation = true;
    Fails(() => Publish(remote), "returned to private staging");
    Require(!remote.List(publicRoot).Contains("cms"), "The failed first install left unverified code live.");
    Require(remote.List(privateRoot).Single().StartsWith("engine-stage-"), "The failed tree was not returned to staging.");
}, withEngine: false);

Run("complete staging and config preservation", remote =>
{
    Publish(remote);
    Require(remote.Read(live + "/engine.php") == "new engine", "The live engine did not switch.");
    Require(remote.Read(live + "/modules/module.php") == "new module", "The module did not switch with the engine.");
    Require(remote.Read(live + "/config.php") == "server configuration", "The live configuration was lost.");
    string backup = remote.List(privateRoot).Single(name => name.StartsWith("engine-rollback-"));
    Require(remote.Read(privateRoot + "/" + backup + "/engine.php") == "old engine", "The rollback tree was lost.");
    Require(!remote.List(privateRoot).Contains("engine-deploy.lock"), "The completed deployment retained its lock.");
});

Run("interrupted upload", remote =>
{
    remote.FailUpload = true;
    Fails(() => Publish(remote), "simulated interrupted upload");
    Require(remote.Read(live + "/engine.php") == "old engine", "The interrupted upload reached the live engine.");
    Require(remote.Renames == 0, "A partial stage entered activation.");
});

Run("corrupt readback", remote =>
{
    remote.CorruptUpload = true;
    Fails(() => Publish(remote), "did not match the verified bytes");
    Require(remote.Read(live + "/engine.php") == "old engine", "The corrupt upload reached the live engine.");
    Require(remote.Renames == 0, "A corrupt stage entered activation.");
});

Run("directory activation failure", remote =>
{
    remote.FailActivation = true;
    Fails(() => Publish(remote), "previous engine was restored");
    Require(remote.Read(live + "/engine.php") == "old engine", "Activation failure did not restore the old engine.");
    Require(!remote.List(privateRoot).Contains("engine-deploy.lock"), "A restored deployment retained its lock.");
});

Run("activation acknowledgement lost", remote =>
{
    remote.LoseActivationReply = true;
    Publish(remote);
    Require(remote.Read(live + "/engine.php") == "new engine", "A completed activation was not recognized.");
});

Run("post-activation verification failure", remote =>
{
    remote.CorruptActivation = true;
    Fails(() => Publish(remote), "previous engine was restored");
    Require(remote.Read(live + "/engine.php") == "old engine", "Verification failure did not restore the old engine.");
});

Run("unrecoverable connection failure", remote =>
{
    remote.FailActivation = true;
    remote.FailRestore = true;
    Fails(() => Publish(remote), "before removing");
    Require(remote.List(privateRoot).Contains("engine-deploy.lock"), "Another deployment could start during recovery.");
    string backup = remote.List(privateRoot).Single(name => name.StartsWith("engine-rollback-"));
    Require(remote.Read(privateRoot + "/" + backup + "/engine.php") == "old engine", "The original engine was lost during failed recovery.");
});

return;

static void Publish(FixtureRemote remote)
{
    var plan = new EngineLayout.Plan { Root = remote.Source, Version = "2.50.1" };
    plan.Files.Add((Path.Combine(remote.Source, "engine.php"), "engine.php"));
    plan.Files.Add((Path.Combine(remote.Source, "module.php"), "modules/module.php"));
    EngineDeployment.Publish(plan, publicRoot, privateRoot, remote, _ => { });
}

static void Run(string name, Action<FixtureRemote> test, bool withEngine = true)
{
    using var remote = new FixtureRemote(publicRoot, privateRoot, withEngine);
    test(remote);
    Console.WriteLine($"PASS: {name}");
}

static void Fails(Action operation, string message)
{
    try { operation(); }
    catch (InvalidOperationException failure) when (failure.Message.Contains(message, StringComparison.Ordinal)) { return; }
    throw new InvalidOperationException($"Expected deployment failure containing '{message}'.");
}

static void Require(bool expected, string message)
{
    if (!expected) throw new InvalidOperationException(message);
}

sealed class FixtureRemote : IEngineRemote, IDisposable
{
    private readonly DirectoryInfo _root = Directory.CreateTempSubdirectory("pagecore-deploy-test-");

    public FixtureRemote(string website, string privateRoot, bool withEngine)
    {
        Directory.CreateDirectory(Local(privateRoot));
        Directory.CreateDirectory(Local(website));
        if (withEngine)
        {
            Directory.CreateDirectory(Local(website + "/cms/modules"));
            File.WriteAllText(Local(website + "/cms/engine.php"), "old engine");
            File.WriteAllText(Local(website + "/cms/modules/module.php"), "old module");
            File.WriteAllText(Local(website + "/cms/config.php"), "server configuration");
        }
        Directory.CreateDirectory(Source);
        File.WriteAllText(Path.Combine(Source, "engine.php"), "new engine");
        File.WriteAllText(Path.Combine(Source, "module.php"), "new module");
    }

    public string Source => Path.Combine(_root.FullName, "source");
    public bool FailUpload { get; set; }
    public bool CorruptUpload { get; set; }
    public bool FailActivation { get; set; }
    public bool LoseActivationReply { get; set; }
    public bool CorruptActivation { get; set; }
    public bool FailRestore { get; set; }
    public int Renames { get; private set; }
    public int Moves { get; private set; }

    private string Local(string path) => Path.Combine(_root.FullName, path.TrimStart('/'));
    public string Read(string path) => File.ReadAllText(Local(path));
    public HashSet<string> List(string directory) => Directory.GetFileSystemEntries(Local(directory))
        .Select(path => Path.GetFileName(path)).ToHashSet(StringComparer.Ordinal);
    public void CreateDirectory(string directory) => Directory.CreateDirectory(Local(directory));
    public void RemoveDirectory(string directory) => Directory.Delete(Local(directory));

    public void Upload(string localPath, string remotePath)
    {
        if (FailUpload && remotePath.EndsWith("/modules/module.php"))
            throw new IOException("simulated interrupted upload");
        string destination = Local(remotePath);
        Directory.CreateDirectory(Path.GetDirectoryName(destination)!);
        File.Copy(localPath, destination, overwrite: true);
        if (CorruptUpload) File.AppendAllText(destination, "bad bytes");
    }

    public void Download(string remotePath, string localPath) => File.Copy(Local(remotePath), localPath, overwrite: true);

    public void Rename(params (string Source, string Target)[] moves)
    {
        Renames++;
        foreach (var (source, target) in moves)
        {
            Moves++;
            bool activating = source.Contains("/engine-stage-") && target.EndsWith("/cms");
            if (activating && FailActivation) throw new IOException("simulated activation failure");
            if (source.Contains("/engine-rollback-") && FailRestore) throw new IOException("simulated recovery failure");
            Directory.Move(Local(source), Local(target));
            if (activating && CorruptActivation) File.AppendAllText(Local(target + "/engine.php"), "bad bytes");
            if (activating && LoseActivationReply) throw new IOException("simulated lost activation reply");
        }
    }

    public void Dispose() => _root.Delete(recursive: true);
}
