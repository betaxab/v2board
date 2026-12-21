<?php

namespace Tests;

use App\Models\User;
use App\Services\TrafficService;
use App\Utils\CacheKey;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

abstract class TrafficPostingTestCase extends TrafficDatabaseTestCase
{
    protected TrafficService $traffic;
    protected PhpRedisConnection $other;

    /** 仅连接显式传入的私有套接字和临时随机数据库。 */
    protected function setUp(): void
    {
        $socket = getenv('TEST_REDIS_SOCKET');
        if (!$socket || !getenv('TEST_MYSQL_URL')) {
            $this->markTestSkipped('Set TEST_REDIS_SOCKET and TEST_MYSQL_URL to run posting tests.');
        }
        parent::setUp();
        $this->traffic = new TrafficService();
        $socket = realpath($socket);
        $this->assertStringStartsWith(realpath(sys_get_temp_dir()) . '/', $socket);
        $this->assertSame('socket', filetype($socket));
        $this->assertSame(0, fileperms(dirname($socket)) & 0077);
        $prefix = 'posting_' . bin2hex(random_bytes(12)) . ':';
        $reader = $this->connect($socket, $prefix);
        $this->other = $this->connect($socket, $prefix);
        Redis::swap($reader);
        $this->beforeApplicationDestroyed(function () use ($reader, $prefix) {
            DB::purge('contender');
            $keys = $this->other->keys('*');
            foreach ($keys as $key) {
                $this->assertStringStartsWith($prefix, $key);
                $this->other->del(substr($key, strlen($prefix)));
            }
            $this->other->disconnect();
            $reader->disconnect();
        });
        $this->other->set(CacheKey::TRAFFIC_SEQUENCE, '0');
        $this->installSchema();
        config(['database.connections.contender' => config('database.connections.traffic')]);
        $this->assertSame(DB::getDatabaseName(), DB::connection('contender')->scalar('SELECT DATABASE()'));
        $this->assertNotSame(DB::connection()->getPdo(), DB::connection('contender')->getPdo());
        foreach ([7, 8] as $id) {
            DB::table('v2_user')->insert([
                'id' => $id, 'email' => "test{$id}@example.test", 'password' => 'unused',
                'uuid' => "uuid{$id}", 'token' => "token{$id}", 'transfer_enable' => 100,
                'created_at' => 1, 'updated_at' => 1,
            ]);
        }
    }

    /** 两个 Redis 客户端仅共享当前用例的前缀。 */
    private function connect(string $socket, string $prefix): PhpRedisConnection
    {
        $client = new \Redis();
        $this->assertTrue($client->connect($socket));
        $this->assertTrue($client->setOption(\Redis::OPT_PREFIX, $prefix));
        return new PhpRedisConnection($client);
    }

    /** 发布独立上报并返回可供重投的身份。 */
    protected function publish(array $users): string
    {
        $id = (string) Str::uuid();
        $this->traffic->publish($id, $this->traffic->nextSequence(), $users);
        return $id;
    }

    /** 按用户分别断言上传和下载，避免合计掩盖方向错误。 */
    protected function usage(int $id, int $up, int $down): void
    {
        $user = User::findOrFail($id);
        $this->assertSame([$up, $down], [(int) $user->u, (int) $user->d]);
    }
}
