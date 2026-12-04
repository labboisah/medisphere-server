<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class UpdateService
{
    private const REMOTE = 'origin';

    private const BRANCH = 'main';

    private const GUIDE_PATH = 'docs/update/guide.md';

    private const MANIFEST_PATH = 'deploy/update-manifest.json';

    public function status(): array
    {
        $local = $this->gitOutput(['rev-parse', 'HEAD']);
        if ($local === null) {
            return $this->statusResult(null, null, false, 'Unable to read the local Git commit.');
        }

        $remoteUrl = $this->gitOutput(['remote', 'get-url', self::REMOTE]);
        if ($remoteUrl === null || ! $this->isExpectedRemote($remoteUrl)) {
            return $this->statusResult($local, null, false, 'The origin remote is not the MediSphere Server GitHub repository.');
        }

        $fetch = $this->runProcess([
            $this->gitExecutable(),
            'fetch',
            '--quiet',
            self::REMOTE,
            self::BRANCH.':refs/remotes/'.self::REMOTE.'/'.self::BRANCH,
        ], timeout: 30);
        if ($fetch['return_code'] !== 0) {
            return $this->statusResult($local, null, false, 'Unable to fetch origin/main: '.implode("\n", $fetch['output']));
        }

        $remote = $this->gitOutput(['rev-parse', 'refs/remotes/'.self::REMOTE.'/'.self::BRANCH]);
        $branch = $this->gitOutput(['branch', '--show-current']);
        $dirty = $this->gitOutput(['status', '--porcelain', '--untracked-files=normal']);
        $counts = $this->gitOutput(['rev-list', '--left-right', '--count', 'HEAD...refs/remotes/'.self::REMOTE.'/'.self::BRANCH]);

        if ($remote === null || $branch === null || $dirty === null || $counts === null) {
            return $this->statusResult($local, $remote, false, 'Unable to compare the local branch with origin/main.');
        }

        [$ahead, $behind] = array_pad(array_map('intval', preg_split('/\s+/', trim($counts))), 2, 0);
        $reason = null;
        if ($branch !== self::BRANCH) {
            $reason = 'Updates are available only when the checked-out branch is main.';
        } elseif (trim($dirty) !== '') {
            $reason = 'The working tree has local changes. Commit or otherwise safely preserve them before updating.';
        } elseif ($ahead > 0 && $behind > 0) {
            $reason = 'The local main branch has diverged from origin/main; automatic updates are blocked.';
        } elseif ($ahead > 0) {
            $reason = 'The local main branch is ahead of origin/main; automatic updates are blocked.';
        }

        $hasUpdate = $reason === null && $behind > 0;
        $guide = null;
        $manifest = null;
        if ($hasUpdate) {
            try {
                $guide = $this->fileAtRef(self::GUIDE_PATH);
                $manifest = $this->manifestFromJson($this->fileAtRef(self::MANIFEST_PATH));
            } catch (Throwable $exception) {
                $reason = $exception->getMessage();
                $hasUpdate = false;
            }
        }

        return [
            'local' => $local,
            'remote' => $remote,
            'has_update' => $hasUpdate,
            'reason' => $reason,
            'guide' => $guide,
            'manifest' => $manifest,
        ];
    }

    public function getRemoteCommit(): ?string
    {
        return $this->status()['remote'];
    }

    public function getLocalCommit(): ?string
    {
        return $this->gitOutput(['rev-parse', 'HEAD']);
    }

    public function hasUpdate(): bool
    {
        return $this->status()['has_update'];
    }

    public function update(?callable $emit = null, ?callable $executor = null): array
    {
        $emit ??= static function (array $event): void {};
        $lock = Cache::lock('server-system-update', 3600);
        if (! $lock->get()) {
            $message = 'Another server update is already running.';
            $emit(['type' => 'run_failed', 'message' => $message]);

            return ['success' => false, 'message' => $message];
        }

        try {
            return $this->performUpdate($emit, $executor);
        } finally {
            $lock->release();
        }
    }

    private function performUpdate(callable $emit, ?callable $executor): array
    {
        if ($executor) {
            $manifestPath = base_path(self::MANIFEST_PATH);
            $manifest = is_file($manifestPath)
                ? $this->manifestFromJson((string) file_get_contents($manifestPath))
                : ['artisan_commands' => [], 'seeders' => []];
        } else {
            $state = $this->status();
            if (! $state['has_update']) {
                $message = $state['reason'] ?? 'The server is already up to date.';
                $emit(['type' => 'run_failed', 'message' => $message]);

                return ['success' => false, 'message' => $message];
            }
            $manifest = $state['manifest'];
        }

        $steps = $this->stepsForManifest($manifest);
        $totalSteps = count($steps) + 2;
        $stepNumber = 0;
        $maintenanceEnabled = false;
        $success = false;
        $results = [];

        try {
            $stepNumber++;
            $maintenance = $this->executeStep(
                ['title' => 'Enable maintenance mode', 'command' => [$this->phpExecutable(), 'artisan', 'down']],
                $stepNumber,
                $totalSteps,
                $emit,
                $executor,
            );
            $results[] = $maintenance;
            if ($maintenance['return_code'] !== 0) {
                throw new RuntimeException('Could not enable maintenance mode.');
            }
            $maintenanceEnabled = true;

            foreach ($steps as $step) {
                $stepNumber++;
                $result = $this->executeStep($step, $stepNumber, $totalSteps, $emit, $executor);
                $results[] = $result;
                if ($result['return_code'] !== 0) {
                    throw new RuntimeException($step['title'].' failed.');
                }
            }

            $success = true;
        } catch (Throwable $exception) {
            $emit(['type' => 'run_failed', 'message' => $exception->getMessage()]);
        } finally {
            if ($maintenanceEnabled) {
                $stepNumber++;
                $restore = $this->executeStep(
                    ['title' => 'Restore server availability', 'command' => [$this->phpExecutable(), 'artisan', 'up']],
                    $stepNumber,
                    $totalSteps,
                    $emit,
                    $executor,
                );
                $results[] = $restore;
                if ($restore['return_code'] !== 0) {
                    $success = false;
                    $emit(['type' => 'run_failed', 'message' => 'The update finished, but maintenance mode could not be disabled. Run `php artisan up` from the server directory.']);
                }
            }
        }

        if ($success) {
            $emit(['type' => 'run_completed', 'message' => 'Server update completed successfully.']);
        }

        return ['success' => $success, 'results' => $results];
    }

    public function stepsForManifest(array $manifest): array
    {
        $steps = [
            [
                'title' => 'Pull latest code from origin/main',
                'command' => [$this->gitExecutable(), 'merge', '--ff-only', 'refs/remotes/'.self::REMOTE.'/'.self::BRANCH],
            ],
            [
                'title' => 'Install Composer dependencies from composer.lock',
                'command' => $this->composerCommand(),
            ],
            [
                'title' => 'Run database migrations',
                'command' => [$this->phpExecutable(), 'artisan', 'migrate', '--force'],
            ],
        ];

        foreach ($manifest['artisan_commands'] as $entry) {
            $steps[] = [
                'title' => 'Run Artisan command: '.$entry['command'],
                'command' => array_merge(
                    [$this->phpExecutable(), 'artisan', $entry['command']],
                    $entry['arguments'],
                ),
            ];
        }

        foreach ($manifest['seeders'] as $seeder) {
            $steps[] = [
                'title' => 'Run seeder: '.$seeder,
                'command' => [$this->phpExecutable(), 'artisan', 'db:seed', '--class='.$seeder, '--force'],
            ];
        }

        $steps[] = [
            'title' => 'Clear Laravel optimization caches',
            'command' => [$this->phpExecutable(), 'artisan', 'optimize:clear'],
        ];

        return $steps;
    }

    public function manifestFromJson(string $json): array
    {
        try {
            $manifest = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('The update manifest is not valid JSON.', previous: $exception);
        }

        if (! is_array($manifest)
            || array_diff(array_keys($manifest), ['artisan_commands', 'seeders']) !== []
            || ! is_array($manifest['artisan_commands'] ?? null)
            || ! is_array($manifest['seeders'] ?? null)) {
            throw new RuntimeException('The update manifest must contain only artisan_commands and seeders arrays.');
        }

        $commands = [];
        foreach ($manifest['artisan_commands'] as $entry) {
            if (! is_array($entry)
                || ! is_string($entry['command'] ?? null)
                || ! preg_match('/\A[a-zA-Z0-9:_-]+\z/', $entry['command'])
                || ! is_array($entry['arguments'] ?? [])
                || array_diff(array_keys($entry), ['command', 'arguments']) !== []) {
                throw new RuntimeException('Each manifest Artisan command must have a valid command name and optional arguments array.');
            }
            foreach ($entry['arguments'] ?? [] as $argument) {
                if (! is_string($argument) || str_contains($argument, "\0")) {
                    throw new RuntimeException('Manifest Artisan arguments must be strings without null bytes.');
                }
            }
            $commands[] = [
                'command' => $entry['command'],
                'arguments' => array_values($entry['arguments'] ?? []),
            ];
        }

        $seeders = [];
        foreach ($manifest['seeders'] as $seeder) {
            if (! is_string($seeder)
                || ! preg_match('/\ADatabase\\\\Seeders\\\\[A-Za-z_][A-Za-z0-9_\\\\]*\z/', $seeder)) {
                throw new RuntimeException('Manifest seeders must be fully qualified Database\\Seeders classes.');
            }
            $seeders[] = $seeder;
        }

        return ['artisan_commands' => $commands, 'seeders' => $seeders];
    }

    private function executeStep(
        array $step,
        int $number,
        int $total,
        callable $emit,
        ?callable $executor,
    ): array {
        $emit([
            'type' => 'step_started',
            'step' => $number,
            'total' => $total,
            'title' => $step['title'],
            'progress' => (int) floor((($number - 1) / $total) * 100),
        ]);

        $execution = $executor
            ? $executor($step)
            : $this->runProcess($step['command'], function (string $output) use ($emit, $number): void {
                $emit(['type' => 'output', 'step' => $number, 'text' => $output]);
            });

        $result = [
            'title' => $step['title'],
            'output' => $execution['output'],
            'return_code' => $execution['return_code'],
        ];
        $emit([
            'type' => $execution['return_code'] === 0 ? 'step_completed' : 'step_failed',
            'step' => $number,
            'total' => $total,
            'title' => $step['title'],
            'progress' => (int) floor(($number / $total) * 100),
        ]);

        return $result;
    }

    private function statusResult(?string $local, ?string $remote, bool $hasUpdate, string $reason): array
    {
        return [
            'local' => $local,
            'remote' => $remote,
            'has_update' => $hasUpdate,
            'reason' => $reason,
            'guide' => null,
            'manifest' => null,
        ];
    }

    private function isExpectedRemote(string $remote): bool
    {
        $remote = strtolower(trim($remote));

        return in_array($remote, [
            'https://github.com/labboisah/medisphere-server.git',
            'https://github.com/labboisah/medisphere-server',
            'git@github.com:labboisah/medisphere-server.git',
            'ssh://git@github.com/labboisah/medisphere-server.git',
        ], true);
    }

    private function fileAtRef(string $path): string
    {
        $contents = $this->gitOutput(['show', 'refs/remotes/'.self::REMOTE.'/'.self::BRANCH.':'.$path]);
        if ($contents === null) {
            throw new RuntimeException("The update is missing required file {$path}.");
        }

        return $contents;
    }

    private function gitOutput(array $arguments): ?string
    {
        $execution = $this->runProcess(array_merge([$this->gitExecutable()], $arguments), timeout: 30);

        return $execution['return_code'] === 0 ? trim(implode("\n", $execution['output'])) : null;
    }

    private function runProcess(array $command, ?callable $onOutput = null, int $timeout = 1800): array
    {
        $process = new Process($command, base_path());
        $process->setTimeout($timeout);
        $output = '';
        try {
            $process->run(function (string $type, string $buffer) use (&$output, $onOutput): void {
                $output .= $buffer;
                if ($onOutput) {
                    $onOutput($buffer);
                }
            });
        } catch (Throwable $exception) {
            if ($onOutput) {
                $onOutput($exception->getMessage());
            }

            return ['output' => [$exception->getMessage()], 'return_code' => 1];
        }

        $combined = trim($output);

        return [
            'output' => $combined === '' ? [] : preg_split('/\R/', $combined),
            'return_code' => $process->getExitCode() ?? 1,
        ];
    }

    private function composerCommand(): array
    {
        $command = [$this->composerExecutable(), 'install', '--no-interaction', '--prefer-dist', '--optimize-autoloader'];
        if (app()->isProduction()) {
            $command[] = '--no-dev';
        }

        return $command;
    }

    private function gitExecutable(): string
    {
        return $this->firstExistingExecutable([
            'C:\\laragon\\bin\\git\\cmd\\git.exe',
            'C:\\Program Files\\Git\\cmd\\git.exe',
        ], 'git');
    }

    private function composerExecutable(): string
    {
        return $this->firstExistingExecutable([
            'C:\\laragon\\bin\\composer\\composer.bat',
            'C:\\laragon\\bin\\composer\\composer',
        ], PHP_OS_FAMILY === 'Windows' ? 'composer.bat' : 'composer');
    }

    private function phpExecutable(): string
    {
        $php = PHP_BINARY ?: 'php';
        if (PHP_OS_FAMILY === 'Windows' && in_array(strtolower(basename($php)), ['php-cgi.exe', 'php-win.exe'], true)) {
            $candidate = dirname($php).DIRECTORY_SEPARATOR.'php.exe';
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return $php;
    }

    private function firstExistingExecutable(array $candidates, string $fallback): string
    {
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return $fallback;
    }
}
