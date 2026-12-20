<?php

namespace Tests\Feature\Server;

use App\Jobs\TrafficFetchJob;
use App\Services\UserService;
use App\Utils\TrafficBatch;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('redis')]
class TrafficBatchRedisTest extends TestCase
{
    private string $socket;
    private string $prefix;
    private PhpRedisConnection $reader;
    private PhpRedisConnection $writer;

    /** 仅允许使用显式指定、位于私有临时目录中的 Unix 套接字。 */
    protected function setUp(): void
    {
        parent::setUp();
        $path = getenv('TEST_REDIS_SOCKET');
        if (!$path) {
            $this->markTestSkipped('Set TEST_REDIS_SOCKET to a private Redis test socket.');
        }
        $this->assertTrue(extension_loaded('redis'));
        $socket = realpath($path);
        $this->assertIsString($socket);
        $this->assertStringStartsWith(realpath(sys_get_temp_dir()) . '/', $socket);
        $this->assertSame('socket', filetype($socket));
        $this->assertSame(0, fileperms(dirname($socket)) & 0077);
        $this->socket = $socket;
        $this->prefix = 'test_traffic_' . bin2hex(random_bytes(12)) . ':';
        $this->reader = $this->connect();
        $this->writer = $this->connect();
        Redis::swap($this->reader);
        config(['queue.traffic_batches' => true]);
    }

    /** 两个客户端只共享本用例的前缀，不加载应用 Redis 地址。 */
    private function connect(): PhpRedisConnection
    {
        $client = new \Redis();
        $this->assertTrue($client->connect($this->socket));
        $this->assertTrue($client->setOption(\Redis::OPT_PREFIX, $this->prefix));
        return new PhpRedisConnection($client);
    }

    /** 只释放临时前缀内测试创建的四个键。 */
    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            $this->writer->del(TrafficBatch::PENDING, TrafficBatch::SEQUENCE, 'v2board_upload_traffic', 'v2board_download_traffic');
            $this->writer->disconnect();
        }
        if (isset($this->reader)) {
            $this->reader->disconnect();
        }
        parent::tearDown();
    }

    /** 空哈希可安全退出，顺序键缺失时不能隐式创建新序号。 */
    public function testEmptyInspectionAndMissingSequence(): void
    {
        $this->artisan('traffic:update')->assertSuccessful();
        try {
            TrafficBatch::nextSequence();
            $this->fail('Missing sequence was ignored.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Traffic sequence is not initialized.', $e->getMessage());
        }
        $this->assertSame(0, $this->writer->exists(TrafficBatch::SEQUENCE));
    }

    /** 在真实连接中先发布后重投，同一标识的冲突内容不能覆盖原记录。 */
    public function testRedeliveryAfterLostAcknowledgement(): void
    {
        Bus::fake();
        $this->writer->set(TrafficBatch::SEQUENCE, '40');
        (new UserService())->trafficFetch(['id' => 17, 'rate' => '0.29'], 'v2node', [7 => [100, 200]]);
        $job = Bus::dispatched(TrafficFetchJob::class)->sole();
        $job->handle();
        $before = $this->writer->hgetall(TrafficBatch::PENDING);
        $this->assertCount(1, $before);
        $id = array_key_first($before);
        $this->assertSame(['v' => 1, 'seq' => 41, 'users' => [7 => [29, 58]]], json_decode($before[$id], true));

        Redis::swap($this->writer);
        unserialize(serialize($job))->handle();
        $this->assertSame($before, $this->reader->hgetall(TrafficBatch::PENDING));
        try {
            TrafficBatch::publish($id, 41, [7 => [999, 999]]);
            $this->fail('Conflict was ignored.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to confirm traffic batch.', $e->getMessage());
        }
        $this->assertSame($before, $this->reader->hgetall(TrafficBatch::PENDING));
        $this->assertSame(-1, $this->reader->ttl(TrafficBatch::PENDING));
    }

    /** 读取第一份时插入新批次，重连后逐一核对所有标识、序号和用量。 */
    public function testConcurrentPublicationAndRestart(): void
    {
        $expected = [];
        for ($i = 1; $i <= 120; $i++) {
            $id = (string) Str::uuid();
            $expected[$id] = $i;
            TrafficBatch::publish($id, $i, [7 => [$i, 0]]);
        }

        $seen = [];
        $extra = (string) Str::uuid();
        foreach (TrafficBatch::pending() as $id => $batch) {
            if (!$seen) {
                Redis::swap($this->writer);
                TrafficBatch::publish($extra, 121, [7 => [121, 0]]);
                Redis::swap($this->reader);
            }
            $this->assertArrayNotHasKey($id, $seen);
            $seen[$id] = $batch['seq'];
        }
        $this->assertSame([], array_diff_assoc($expected, $seen));
        $this->reader->disconnect();
        $this->reader = $this->connect();
        Redis::swap($this->reader);
        $expected[$extra] = 121;
        $this->assertSame(121, TrafficBatch::pendingCount());
        foreach (TrafficBatch::pending() as $id => $batch) {
            $this->assertSame($expected[$id], $batch['seq']);
            $this->assertSame([7 => [$expected[$id], 0]], $batch['users']);
            unset($expected[$id]);
        }
        $this->assertSame([], $expected);
    }

    /** 两次命令检查都不清理数据，超出整型上限的总量仍以十进制精确显示。 */
    public function testLargeBatchAndLegacyAreReadOnly(): void
    {
        $users = array_fill(1, 7000, [1, 0]);
        $users[1] = [PHP_INT_MAX];
        $users[2] = [1 => 7];
        $id = (string) Str::uuid();
        (new TrafficFetchJob($users, ['rate' => 1], 'v2node', $id, 12))->handle();
        $this->writer->hset('v2board_upload_traffic', 7, 10);
        $this->writer->hset('v2board_download_traffic', 8, 20);
        $original = $this->writer->hget(TrafficBatch::PENDING, $id);
        $batch = iterator_to_array(TrafficBatch::pending())[$id];
        $this->assertCount(7000, $batch['users']);
        $this->assertSame([PHP_INT_MAX, 0], $batch['users'][1]);
        $this->assertSame([0, 7], $batch['users'][2]);

        for ($i = 0; $i < 2; $i++) {
            $this->artisan('traffic:update')
                ->expectsOutput('Batches: 1, upload: 9223372036854782805, download: 7, pending: 1')
                ->expectsOutput('Legacy users: 2, upload: 10, download: 20')
                ->expectsOutput('Traffic pending. No usage was posted.')
                ->assertFailed();
            $this->assertSame($original, $this->writer->hget(TrafficBatch::PENDING, $id));
            $this->assertSame([7 => '10'], $this->writer->hgetall('v2board_upload_traffic'));
            $this->assertSame([8 => '20'], $this->writer->hgetall('v2board_download_traffic'));
        }
    }
}
