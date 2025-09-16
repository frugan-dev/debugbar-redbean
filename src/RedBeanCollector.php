<?php

declare(strict_types=1);

namespace Frugan\DebugbarRedbean;

use DebugBar\DataCollector\AssetProvider;
use DebugBar\DataCollector\DataCollector;
use DebugBar\DataCollector\Renderable;
use RedBeanPHP\Facade;
use RedBeanPHP\Facade as R;
use RedBeanPHP\Logger\RDefault;

/**
 * RedBean Collector for PHP DebugBar.
 * 
 * Compatible with SQLQueriesWidget and maintains compatibility 
 * with the original filisko/debugbar-redbean package.
 * 
 * @author Frugan <dev@frugan.it>
 */
class RedBeanCollector extends DataCollector implements Renderable, AssetProvider
{
    /**
     * Compatibility flag with original filisko/debugbar-redbean.
     */
    public static bool $showKeepCache = true;

    protected ?RDefault $logger = null;
    protected mixed $db = null;
    protected bool $durationBackground = true;
    protected bool $renderSqlWithParams = true;

    /**
     * @param RDefault|object|null $loggerOrDb RedBean logger or database interface
     * @param bool $renderSqlWithParams Whether to render SQL with parameters
     */
    public function __construct($loggerOrDb = null, bool $renderSqlWithParams = true)
    {
        $this->renderSqlWithParams = $renderSqlWithParams;

        if ($loggerOrDb instanceof RDefault) {
            $this->logger = $loggerOrDb;
        } elseif ($loggerOrDb && method_exists($loggerOrDb, 'getLogger')) {
            $this->db = $loggerOrDb;
            $this->logger = $this->db->getLogger();
        } else {
            $this->setupLogger();
        }
    }

    /**
     * Collect RedBean query data in PDOCollector-compatible format.
     */
    public function collect(): array
    {
        $data = [
            'nb_statements' => 0,
            'nb_failed_statements' => 0,
            'accumulated_duration' => 0,
            'accumulated_duration_str' => '0ms',
            'memory_usage' => 0,
            'memory_usage_str' => '0B',
            'peak_memory_usage' => 0,
            'peak_memory_usage_str' => '0B',
            'statements' => [],
        ];

        try {
            $logs = $this->getLogs();
            $statements = [];
            $totalTime = 0;

            foreach ($logs as $log) {
                if (empty(trim((string) $log))) {
                    continue;
                }

                $statement = $this->parseLogEntry($log);
                if ($statement !== null) {
                    $statements[] = $statement;
                    $totalTime += $statement['duration'];
                }
            }

            // Add duration background percentages for visualization
            if ($this->durationBackground && $totalTime > 0) {
                $this->addDurationPercentages($statements, $totalTime);
            }

            $data['nb_statements'] = count($statements);
            $data['accumulated_duration'] = $totalTime;
            $data['accumulated_duration_str'] = $this->getDataFormatter()->formatDuration($totalTime);
            $data['statements'] = $statements;

        } catch (\Throwable $e) {
            $data = $this->createErrorStatement($e, $data);
        }

        return $data;
    }

    public function getName(): string
    {
        return 'redbean';
    }

    /**
     * Widget configuration for DebugBar.
     */
    public function getWidgets(): array
    {
        return [
            'redbean' => [
                'icon' => 'database',
                'widget' => 'PhpDebugBar.Widgets.SQLQueriesWidget',
                'map' => 'redbean',
                'default' => '[]',
            ],
            'redbean:badge' => [
                'map' => 'redbean.nb_statements',
                'default' => 0,
            ],
        ];
    }

    /**
     * Required assets for SQLQueriesWidget.
     */
    public function getAssets(): array
    {
        return [
            'css' => 'widgets/sqlqueries/widget.css',
            'js' => 'widgets/sqlqueries/widget.js',
        ];
    }

    public function setRenderSqlWithParams(bool $enabled = true): self
    {
        $this->renderSqlWithParams = $enabled;
        return $this;
    }

    public function setDurationBackground(bool $enabled): self
    {
        $this->durationBackground = $enabled;
        return $this;
    }

    protected function setupLogger(): void
    {
        if (!class_exists(Facade::class) || !method_exists(R::class, 'getLogger')) {
            return;
        }

        $this->logger = R::getLogger();

        if ($this->logger === null) {
            $this->logger = new RDefault();
            R::debug($this->logger, 1);
        }
    }

    protected function getLogs(): array
    {
        // Try database interface first, then logger
        if ($this->db && method_exists($this->db, 'getLogs')) {
            $logsString = $this->db->getLogs();
            if ($logsString) {
                return array_filter(array_map('trim', explode(PHP_EOL, (string) $logsString)));
            }
        }

        if ($this->logger && method_exists($this->logger, 'getLogs')) {
            $logs = $this->logger->getLogs();
            return is_array($logs) ? $logs : [];
        }

        return [];
    }

    protected function parseLogEntry(string $logEntry): ?array
    {
        $logEntry = trim($logEntry);
        if (empty($logEntry)) {
            return null;
        }

        $sql = $logEntry;
        $rowCount = null;

        // Extract resultset information
        if (preg_match('/(.+?)\s+--\s+resultset:\s+(\d+)\s+rows?/', $logEntry, $matches)) {
            $sql = trim($matches[1]);
            $rowCount = (int) $matches[2];
        }

        // Remove --keep-cache if compatibility flag is disabled
        if (!static::$showKeepCache) {
            $sql = preg_replace('/\s+--\s*keep-cache\s*$/', '', $sql);
        }

        // Count parameters for display
        $paramCount = substr_count($sql, '?');
        $params = $paramCount > 0 ? array_fill(0, $paramCount, null) : [];

        return [
            'sql' => $sql,
            'row_count' => $rowCount,
            'stmt_id' => null,
            'prepared_stmt' => $sql,
            'params' => (object) $params,
            'duration' => 0, // RedBean basic logger doesn't track timing
            'duration_str' => '0ms',
            'memory' => 0,
            'memory_str' => '0B',
            'end_memory' => 0,
            'end_memory_str' => '0B',
            'is_success' => true,
            'error_code' => null,
            'error_message' => null,
            'connection' => 'redbean',
        ];
    }

    private function addDurationPercentages(array &$statements, float $totalTime): void
    {
        $startPercent = 0;
        foreach ($statements as $i => $statement) {
            $widthPercent = $statement['duration'] / $totalTime * 100;
            $statements[$i]['start_percent'] = round($startPercent, 3);
            $statements[$i]['width_percent'] = round($widthPercent, 3);
            $startPercent += $widthPercent;
        }
    }

    private function createErrorStatement(\Throwable $e, array $data): array
    {
        $data['statements'] = [[
            'sql' => '-- RedBean Collector Error: ' . $e->getMessage(),
            'params' => (object) [],
            'duration' => 0,
            'duration_str' => '0ms',
            'memory' => 0,
            'memory_str' => '0B',
            'is_success' => false,
            'error_code' => 'COLLECTOR_ERROR',
            'error_message' => $e->getMessage(),
            'connection' => 'redbean',
        ]];
        $data['nb_statements'] = 1;
        $data['nb_failed_statements'] = 1;
        return $data;
    }
}