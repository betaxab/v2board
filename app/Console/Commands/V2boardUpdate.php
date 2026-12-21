<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class V2boardUpdate extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'v2board:update';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'v2board 更新';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /** 导入升级脚本，确认统计表结构就绪后再重启队列。 */
    public function handle(): int
    {
        \Artisan::call('config:cache');
        if (!$this->checkTrafficSchema(beforeImport: true)) {
            $this->error('Cannot verify v2_stat_user. Check database access and the manual schema upgrade.');
            return self::FAILURE;
        }

        $file = \File::get(base_path() . '/database/update.sql');
        if (!$file) {
            abort(500, '数据库文件不存在');
        }
        $this->info('正在导入数据库请稍等...');
        foreach (explode(';', $file) as $statement) {
            if (trim($statement) === '') continue;
            try {
                DB::statement($statement);
            } catch (\Exception $e) {
            }
        }

        if (!$this->checkTrafficSchema(beforeImport: false)) {
            $this->error('Traffic schema verification failed. Queue restart cancelled.');
            return self::FAILURE;
        }

        \Artisan::call('horizon:terminate');
        $this->info('更新完毕，队列服务已重启，你无需进行任何操作。');
        return self::SUCCESS;
    }

    /** 导入前允许尚未建表，导入后核对用户重置序号和节点公开名称。 */
    private function checkTrafficSchema(bool $beforeImport): bool
    {
        try {
            if ($beforeImport) {
                return !Schema::hasTable('v2_stat_user') || $this->hasDailyTrafficSchema();
            }

            $users = array_column(Schema::getColumns('v2_user'), null, 'name');
            $sequence = $users['traffic_reset_seq'] ?? null;
            if ($users && (!$sequence || $sequence['type_name'] !== 'bigint'
                || !str_contains($sequence['type'], 'unsigned') || $sequence['nullable']
                || (string) $sequence['default'] !== '0')) {
                return false;
            }

            $columns = array_column(Schema::getColumns('v2_server_v2node'), null, 'name');
            $name = $columns['node_name'] ?? null;
            return $name && $name['nullable'] && $name['type'] === 'varchar(255)'
                && str_starts_with($name['collation'], 'utf8mb4_')
                && $this->hasDailyTrafficSchema();
        } catch (\PDOException) {
            return false;
        }
    }

    /** 检查统计主键、日明细字段和实际参与 MySQL 冲突判断的唯一索引。 */
    private function hasDailyTrafficSchema(): bool
    {
        $columns = array_column(Schema::getColumns('v2_stat_user'), null, 'name');
        $id = $columns['id'] ?? null;
        if (!$id || !$id['auto_increment'] || $id['type_name'] !== 'bigint' || !str_contains($id['type'], 'unsigned')) {
            return false;
        }

        $types = [
            'user_id' => 'int',
            'record_at' => 'int',
            'server_type' => 'char',
            'server_id' => 'int',
            'server_rate' => 'decimal',
            'u' => 'bigint',
            'd' => 'bigint',
            'record_type' => 'char',
            'created_at' => 'int',
            'updated_at' => 'int',
        ];
        foreach ($types as $name => $type) {
            if (($columns[$name]['type_name'] ?? null) !== $type || $columns[$name]['nullable']) {
                return false;
            }
        }

        return $columns['server_rate']['type'] === 'decimal(10,2)'
            && $columns['server_type']['type'] === 'char(11)'
            && $this->hasDailyTrafficIndexes();
    }

    /** 排除会合并不同节点或倍率的旧唯一键及截断节点类型的前缀索引。 */
    private function hasDailyTrafficIndexes(): bool
    {
        $unique = [];
        $hasDateIndex = false;
        foreach (DB::selectFromWriteConnection('SHOW INDEX FROM `v2_stat_user`') as $index) {
            if ($index->Non_unique) {
                if ((int) $index->Seq_in_index === 1 && $index->Column_name === 'record_at') {
                    $hasDateIndex = true;
                }
                continue;
            }
            if ($index->Sub_part !== null) {
                return false;
            }
            $unique[$index->Key_name][$index->Seq_in_index - 1] = $index->Column_name;
        }

        return $hasDateIndex
            && count($unique) === 2
            && ($unique['PRIMARY'] ?? []) === ['id']
            && ($unique['user_node_daily'] ?? []) === ['user_id', 'record_at', 'server_type', 'server_id', 'server_rate'];
    }
}
