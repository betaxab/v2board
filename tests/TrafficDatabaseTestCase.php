<?php

namespace Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

abstract class TrafficDatabaseTestCase extends TestCase
{
    /** 原始 SQL 不受表前缀保护，每个用例只在新建的随机库内运行。 */
    protected function setUp(): void
    {
        parent::setUp();
        $url = env('TEST_MYSQL_URL');
        if (!$url) {
            $this->markTestSkipped('Set TEST_MYSQL_URL to run MySQL traffic tests.');
        }

        config(['database.connections.traffic_admin' => ['url' => $url, 'strict' => true]]);
        $admin = DB::connection('traffic_admin');
        $database = 'traffic_test_' . bin2hex(random_bytes(8));
        $schema = $admin->getSchemaBuilder();
        $schema->createDatabase($database);
        $this->beforeApplicationDestroyed(function () use ($schema, $database) {
            DB::purge('traffic');
            $schema->dropDatabaseIfExists($database);
        });

        $config = $admin->getConfig();
        unset($config['url'], $config['name']);
        $config['database'] = $database;
        config(['database.connections.traffic' => $config]);
        DB::setDefaultConnection('traffic');
        $this->assertSame($database, DB::scalar('SELECT DATABASE()'));
    }

    /** 在一次性数据库中按安装器的分句方式加载实际建表脚本。 */
    protected function installSchema(): void
    {
        foreach (explode(';', file_get_contents(database_path('install.sql'))) as $statement) {
            if (trim($statement) !== '') {
                DB::statement($statement);
            }
        }
    }

    /** 模拟已缓存的登录身份，保留用户路由的认证中间件。 */
    protected function loginTrafficUser(): void
    {
        DB::table('v2_user')->insert([
            'id' => 7, 'group_id' => 3, 'verification_status' => 2, 'email' => 'traffic@example.test',
            'password' => 'unused', 'token' => 'sample', 'uuid' => 'sample', 'transfer_enable' => 1024,
            'expired_at' => null, 'created_at' => 1, 'updated_at' => 1,
        ]);
        config(['cache.default' => 'array']);
        Cache::forever('traffic-session', ['id' => 7]);
        $this->withHeader('authorization', 'traffic-session');
    }

    /** 缓存管理员登录态并返回当前配置下的节点流量查询地址。 */
    protected function loginTrafficAdmin(): string
    {
        config(['cache.default' => 'array']);
        Cache::forever('traffic-admin', ['id' => 1, 'is_admin' => 1]);
        $this->withHeader('authorization', 'traffic-admin');
        $path = config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))));
        return "/api/v1/{$path}/stat/getNodeTraffic";
    }

    /** 构造同一用户同一天同倍率的历史汇总和两条真实节点明细。 */
    protected function insertTraffic(): void
    {
        $day = today()->timestamp;
        foreach ([0, 17, 23] as $id) {
            DB::table('v2_stat_user')->insert([
                'user_id' => 7,
                'server_id' => $id,
                'server_type' => $id ? 'v2node' : 'legacy',
                'server_rate' => '1.00',
                'u' => 10 + $id,
                'd' => 100,
                'record_type' => 'd',
                'record_at' => $day,
                'created_at' => $day,
                'updated_at' => $day,
            ]);
        }
    }
}
