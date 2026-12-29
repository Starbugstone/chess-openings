<?php
/** Run both real targets through the controller's CI gate, without network or builds. */
declare(strict_types=1);
require __DIR__.'/../../scripts/o2switch/deploy.php';
require __DIR__.'/../../scripts/o2switch/target.php';

function routed(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
class RoutingFixture extends HostingDeployer
{
    /** Runs GitHub would hold for this commit, newest first. */
    public array $runs = [];
    public int $builds = 0;
    public array $deployments = [];
    protected function preflight(): void {}
    protected function head(): string { return str_repeat('a', 40); }
    protected function github(string $path, ?array $data = null): array
    {
        if ($data !== null) {
            $this->deployments[] = $data['environment'] ?? $data['state'];
            return ['id' => 1];
        }
        routed(str_starts_with($path, '/actions/workflows/ci.yml/runs?'), 'Only the CI workflow can approve a commit');
        parse_str(substr($path, strlen('/actions/workflows/ci.yml/runs?')), $query);
        routed($query === ['branch' => $this->config['branch'], 'event' => 'push', 'head_sha' => $this->head(), 'per_page' => '1'], 'Ask for push runs of this exact commit on this target branch');
        return ['workflow_runs' => $this->runs];
    }
    protected function build(string $sha, string $id): void
    {
        ++$this->builds;
        mkdir($this->config['root']."/releases/$id", 0700);
    }
    protected function prepare(string $id): void {}
    protected function healthy(string $id): bool { return true; }
}
$base = sys_get_temp_dir().'/chess-routing-'.bin2hex(random_bytes(6));
mkdir($base);
try {
    $configs = [];
    foreach (['preprod' => 'develop', 'production' => 'main'] as $target => $branch) {
        $configs[$target] = ChessTarget::config($target, '/home/account/apps/chess-openings'.($target === 'preprod' ? '-preprod' : ''), PHP_BINARY);
        routed($configs[$target]['branch'] === $branch, "$target must follow $branch");
        $root = "$base/$target";
        mkdir("$root/control", 0700, true);
        foreach (['build.sh', 'prepare.sh'] as $hook) file_put_contents("$root/control/$hook", 'fixture');
        $deployer = new RoutingFixture(array_replace($configs[$target], ['root' => $root, 'repository_path' => $root, 'token_file' => "$root/token", 'custom_build_script' => "$root/control/build.sh", 'custom_prepare_script' => "$root/control/prepare.sh", 'report_github' => true]));
        $good = ['head_sha' => str_repeat('a', 40), 'head_branch' => $branch, 'event' => 'push', 'status' => 'completed', 'conclusion' => 'success', 'head_repository' => ['full_name' => 'Starbugstone/chess-openings']];
        $deployer->command('enable');
        // develop starts at main's own commit, so identical SHAs on both branches are the normal case.
        $other = $branch === 'main' ? 'develop' : 'main';
        foreach (['head_branch' => $other, 'event' => 'pull_request', 'status' => 'in_progress', 'conclusion' => 'failure', 'head_sha' => str_repeat('b', 40), 'head_repository' => ['full_name' => 'fork/chess-openings']] as $key => $value) {
            $deployer->runs = [array_replace($good, [$key => $value])];
            $deployer->command('poll');
            routed($deployer->builds === 0 && !is_link("$root/current"), "A run with another $key must not deploy $target");
        }
        $deployer->runs = [];
        $deployer->command('poll');
        routed($deployer->builds === 0, "$target must wait when its branch has no run");
        $deployer->runs = [$good];
        $deployer->command('poll');
        routed($deployer->builds === 1 && str_starts_with(readlink("$root/current"), "$root/releases/"), "A successful $branch push must deploy $target");
        routed($deployer->deployments[0] === $target, "Report $target deployments under their own GitHub environment");
    }
    foreach (['root', 'repository_path', 'branch', 'url', 'token_file', 'custom_build_script', 'custom_prepare_script'] as $key) {
        routed($configs['preprod'][$key] !== $configs['production'][$key], "The targets must not share $key");
    }
    foreach ([['preprod', '/home/account/apps/chess-openings'], ['production', '/home/account/apps/chess-openings-preprod'], ['staging', '/home/account/apps/chess-openings'], ['preprod', '/home/account/../other/x-preprod']] as [$target, $root]) {
        $refused = false;
        try { ChessTarget::config($target, $root, PHP_BINARY); } catch (RuntimeException) { $refused = true; }
        routed($refused, "Refuse target $target in $root");
    }
    echo "Branch routing passed: each target deploys only its own branch's successful push CI.\n";
} finally {
    HostingDeployer::removeTree($base);
}
