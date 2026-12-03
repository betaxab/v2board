<?php
namespace App\Logging;

use Illuminate\Support\Facades\Log;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use App\Models\Log as LogModel;

class MysqlLoggerHandler extends AbstractProcessingHandler
{
    public function __construct($level = Logger::DEBUG, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
    }

    public function handle(LogRecord $record): bool
    {
        if (!$this->isHandling($record)) {
            return false;
        }
        // Skip formatting and database writes for database exceptions.
        if (($record->context['exception'] ?? null) instanceof \PDOException) {
            $this->logDatabaseFailure();
            return !$this->bubble;
        }
        return parent::handle($record);
    }

    protected function write(LogRecord $record): void
    {
        try {
            $context = $record->context;
            if (isset($context['exception']) && is_object($context['exception'])) {
                $context['exception'] = (array)$context['exception'];
            }
            $request = request();
            $timestamp = $record->datetime->getTimestamp();
            LogModel::insert([
                'title' => $record->message,
                'level' => $record->level->getName(),
                'host' => $request->getSchemeAndHttpHost(),
                'uri' => $request->getRequestUri(),
                'method' => $request->getMethod(),
                'ip' => $request->getClientIp(),
                'data' => json_encode($request->all()),
                'context' => json_encode($context),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
        } catch (\Throwable $e) {
            $this->logDatabaseFailure();
        }
    }

    private function logDatabaseFailure(): void
    {
        try {
            Log::channel('daily')->error('Database failure');
        } catch (\Throwable $e) {
            @error_log('Database failure');
        }
    }

}
