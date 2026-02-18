<?php

namespace Maxidev\Logger\Commands;

use Illuminate\Console\Command;

class TailLogCommand extends Command
{
    protected $signature = 'log:tail {path? : Relative path from storage/logs (e.g. api/fingerprints)}
                                      {--date= : YYYY-MM-DD date of log file (defaults to today)}
                                      {--live : Monitor file continuously like tail -f}';

    protected $description = 'Tail a log file with optional live mode and colored output';

    public function handle(): int
    {
        $logPath = $this->resolveLogPath();

        if (! $logPath) {
            return 1;
        }

        $this->info("Tailing: $logPath\n");

        if ($this->option('live')) {
            $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
            $isWindows ? $this->tailLiveWindows($logPath) : $this->tailLiveUnix($logPath);
        } else {
            $this->readOnce($logPath);
        }

        return 0;
    }

    /**
     * Resolve log path, auto-detecting laravel.log vs daily files.
     * Waits up to 120s for the file to appear instead of crashing.
     */
    private function resolveLogPath(): ?string
    {
        $relativePath = trim($this->argument('path') ?? '', '/');
        $prefix = storage_path('logs/' . ($relativePath ? "$relativePath/" : ''));

        if ($this->option('date')) {
            return $this->waitForFile($prefix . $this->option('date') . '.log');
        }

        $singleFile = $prefix . 'laravel.log';
        $dailyFile = $prefix . date('Y-m-d') . '.log';

        if (file_exists($singleFile)) {
            return $singleFile;
        }

        if (file_exists($dailyFile)) {
            return $dailyFile;
        }

        // Neither exists yet — wait for whichever appears first.
        $this->info('Waiting for log file...');

        $waited = 0;

        while ($waited < 120) {
            if (file_exists($singleFile)) {
                return $singleFile;
            }

            if (file_exists($dailyFile)) {
                return $dailyFile;
            }

            sleep(1);
            $waited++;
        }

        $this->error("No log file found after 120s. Checked:");
        $this->error("  - $singleFile");
        $this->error("  - $dailyFile");

        return null;
    }

    private function waitForFile(string $logPath): ?string
    {
        if (file_exists($logPath)) {
            return $logPath;
        }

        $this->info("Waiting for $logPath ...");

        $waited = 0;

        while ($waited < 120) {
            if (file_exists($logPath)) {
                return $logPath;
            }

            sleep(1);
            $waited++;
        }

        $this->error("Log file not found after 120s: $logPath");

        return null;
    }

    private function readOnce(string $logPath): void
    {
        $lines = file($logPath, FILE_IGNORE_NEW_LINES);

        foreach ($lines as $line) {
            echo $this->colorize($line) . PHP_EOL;
        }
    }

    private function tailLiveWindows(string $logPath): void
    {
        clearstatcache(true, $logPath);
        $lastSize = filesize($logPath) ?: 0;

        while (true) {
            clearstatcache(true, $logPath);
            $size = filesize($logPath);

            // Handle log rotation (file got smaller = rotated).
            if ($size < $lastSize) {
                $lastSize = 0;
            }

            if ($size > $lastSize) {
                $fp = fopen($logPath, 'r');
                fseek($fp, $lastSize);

                while (($line = fgets($fp)) !== false) {
                    $trimmed = rtrim($line);

                    if ($trimmed !== '') {
                        echo $this->colorize($trimmed) . PHP_EOL;
                    }
                }

                fclose($fp);
                $lastSize = $size;
            }

            usleep(500000);
        }
    }

    private function tailLiveUnix(string $logPath): void
    {
        $fp = fopen($logPath, 'r');

        if (! $fp) {
            $this->error("Could not open file.");

            return;
        }

        fseek($fp, 0, SEEK_END);

        while (true) {
            $line = fgets($fp);

            if ($line !== false) {
                $trimmed = rtrim($line);

                if ($trimmed !== '') {
                    echo $this->colorize($trimmed) . PHP_EOL;
                }
            } else {
                usleep(500000);
            }
        }
    }

    private function colorize(string $line): string
    {
        // Match Laravel log format: [YYYY-MM-DD HH:MM:SS] environment.LEVEL:
        if (preg_match('/\.\s*(EMERGENCY|ALERT|CRITICAL|ERROR|WARNING|NOTICE|INFO|DEBUG)\s*:/i', $line, $matches)) {
            $level = strtoupper($matches[1]);

            return match ($level) {
                'EMERGENCY', 'ALERT', 'CRITICAL' => "\033[1;31m$line\033[0m",
                'ERROR'                          => "\033[0;31m$line\033[0m",
                'WARNING'                        => "\033[1;33m$line\033[0m",
                'NOTICE'                         => "\033[0;36m$line\033[0m",
                'INFO'                           => "\033[0;32m$line\033[0m",
                'DEBUG'                          => "\033[0;90m$line\033[0m",
                default                          => $line,
            };
        }

        // Stack trace lines
        if (preg_match('/^\s*(#\d+|at )/', $line)) {
            return "\033[0;90m$line\033[0m";
        }

        // Continuation lines (indented, part of multi-line entry)
        if (str_starts_with($line, '  ') || str_starts_with($line, "\t")) {
            return "\033[0;37m$line\033[0m";
        }

        return $line;
    }
}
