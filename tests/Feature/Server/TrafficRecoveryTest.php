<?php

namespace Tests\Feature\Server;

use App\Utils\CacheKey;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TrafficPostingTestCase;

#[Group('mysql')]
#[Group('redis')]
class TrafficRecoveryTest extends TrafficPostingTestCase
{
    /** 让调用方在提交前后失去结果，下一轮必须自动区分回滚与提交。 */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testLostCommitResult(bool $committed): void
    {
        Bus::fake();
        $id = $this->publish([7 => [10, 20], 8 => [10, 20]]);
        $armed = true;
        Event::listen($committed ? TransactionCommitted::class : TransactionCommitting::class,
            function ($event) use (&$armed) {
                if ($armed && $this->traffic->active()) {
                    $armed = false;
                    throw new RuntimeException('Lost reply');
                }
            });
        $this->artisan('traffic:update')->expectsOutputToContain("Batch {$id} seq=1 attempt=1 upload=20 download=40")->assertFailed();
        $this->assertFalse($armed);
        $this->assertSame(1, $this->traffic->pendingCount());
        $this->assertNotNull($this->traffic->active());
        $this->usage(7, $committed ? 10 : 0, $committed ? 20 : 0);
        $this->publish([7 => [3, 7], 8 => [3, 7]]);
        Redis::swap($this->other);
        $result = $committed ? 'confirmed' : 'retry';
        $this->artisan('traffic:update')->expectsOutputToContain("Recovered batch {$id} seq=1 result={$result}")->assertSuccessful();
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 13, 27);
        $this->usage(8, 13, 27);
        $this->assertNull($this->traffic->active());
        $this->assertSame(0, $this->traffic->pendingCount());
        $this->assertDatabaseCount('v2_stat_user', 0);
        $this->assertDatabaseCount('v2_stat_server', 0);
        Bus::assertNothingDispatched();
    }

    /** 第二连接无法越过持锁事务，超时后保持原记录，恢复不重复入账。 */
    public function testConcurrentRecoveryWaitsForCommit(): void
    {
        $id = $this->publish([7 => [10, 20]]);
        $writer = DB::connection('contender');
        $writer->beginTransaction();
        $writer->table('v2_user')->where('id', 7)->update(['u' => 10, 'd' => 20]);
        $this->traffic->prepare([$id => 1], 7, [0, 0], [10, 20]);
        $active = $this->traffic->active();
        DB::statement('SET SESSION innodb_lock_wait_timeout=1');
        try {
            $this->traffic->recover();
            $this->fail('Read past a pending transaction.');
        } catch (QueryException $error) {
            $this->assertSame(1205, $error->errorInfo[1]);
            $this->assertSame($active, $this->traffic->active());
        } finally {
            $writer->commit();
        }
        $this->traffic->recover();
        $this->usage(7, 10, 20);
        $this->assertSame(0, $this->traffic->pendingCount());
        $this->traffic->prepare([(string) Str::uuid() => 2], 8, [0, 0], [3, 7]);
        $this->traffic->resolve($active, false);
        $this->assertSame(8, $this->traffic->active()['user']);
    }

    /** 重投已清理正文以及完成位部分写入时都只补齐确认。 */
    public function testInterruptedCleanupAndLatePublish(): void
    {
        $a = $this->publish([7 => [10, 0]]);
        $b = $this->publish([7 => [0, 20]]);
        DB::table('v2_user')->where('id', 7)->update(['u' => 10, 'd' => 20]);
        $this->traffic->prepare([$a => 1, $b => 2], 7, [0, 0], [10, 20]);
        $this->traffic->complete([$a => 1]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->assertTrue($this->traffic->completed(2));
        $this->traffic->publish($a, 1, [7 => [10, 0]]);
        $this->publish([7 => [10, 0]]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 20, 20);
        $this->assertSame(0, $this->traffic->pendingCount());
    }

    /** 后接收批次先确认，跨位图分段的早期任务仍须入账。 */
    public function testOutOfOrderAtSegmentBoundary(): void
    {
        $this->other->set(CacheKey::TRAFFIC_SEQUENCE, '65534');
        $sequence = $this->traffic->nextSequence();
        $this->publish([7 => [0, 20]]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->assertFalse($this->traffic->completed($sequence));
        $this->traffic->publish((string) Str::uuid(), $sequence, [7 => [10, 0]]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 10, 20);
    }

    /** 整批用户均不存在时直接确认，重投也不留下待处理事务。 */
    public function testBatchWithOnlyMissingUsersCompletes(): void
    {
        $users = [98 => [1, 2], 99 => [3, 4]];
        $id = $this->publish($users);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->assertTrue($this->traffic->completed(1));
        $this->assertNull($this->traffic->active());

        $this->traffic->publish($id, 1, $users);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->assertSame(0, $this->traffic->pendingCount());
    }

    /** 事务确认依赖的用户意外丢失时，必须保留原批次及确认信息。 */
    public function testMissingConfirmationUserStopsRecovery(): void
    {
        $id = $this->publish([7 => [10, 20], 8 => [3, 7]]);
        $this->traffic->prepare([$id => 1], 7, [0, 0], [10, 20]);
        $active = $this->traffic->active();
        DB::table('v2_user')->where('id', 7)->delete();

        $this->artisan('traffic:update')->assertFailed();
        $this->assertSame($active, $this->traffic->active());
        $this->assertFalse($this->traffic->completed(1));
        $this->assertSame(1, $this->traffic->pendingCount());
        $this->usage(8, 0, 0);
    }

    /** 坏数据与溢出保留重试，同批存在的用户不受无效用户 ID 影响。 */
    public function testInvalidBatchesDoNotBlockIndependentOnes(): void
    {
        $bad = (string) Str::uuid();
        $this->other->hset(CacheKey::TRAFFIC_PENDING, $bad, 'private-data');
        $this->publish([7 => [1, 0], 99 => [1, 0]]);
        DB::table('v2_user')->where('id', 8)->update(['d' => PHP_INT_MAX]);
        $overflow = $this->publish([8 => [1, 1]]);
        $this->publish([7 => [0, 3]]);
        $this->artisan('traffic:update')->doesntExpectOutputToContain('private-data')->assertFailed();
        $this->assertEqualsCanonicalizing([$bad, $overflow], $this->other->hkeys(CacheKey::TRAFFIC_PENDING));
        $this->usage(7, 1, 3);
        $this->usage(8, 0, PHP_INT_MAX);
    }

    /** 第二块写入失败时第一块也必须回滚，重试保持大整数的每个字节。 */
    public function testRollbackAfterFirstChunk(): void
    {
        $rows = [];
        $data = [7 => [9007199254740993, 0]];
        for ($id = 100; $id < 300; $id++) {
            $rows[] = [
                'id' => $id, 'email' => "u{$id}@example.test", 'password' => 'unused',
                'uuid' => "uuid{$id}", 'token' => "token{$id}", 'created_at' => 1, 'updated_at' => 1,
            ];
            $data[$id] = [1, 2];
        }
        DB::table('v2_user')->insert($rows);
        $this->publish($data);
        $blocks = 0;
        DB::listen(function ($query) use (&$blocks) {
            if (str_starts_with($query->sql, 'UPDATE v2_user SET u') && ++$blocks === 2) {
                throw new RuntimeException('Second block interrupted');
            }
        });
        $this->artisan('traffic:update')->assertFailed();
        $this->assertSame(2, $blocks);
        $this->usage(7, 0, 0);
        $this->usage(299, 0, 0);
        $this->assertSame(1, $this->traffic->pendingCount());
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 9007199254740993, 0);
        $this->usage(299, 1, 2);
    }

    /** 提交期间新到的批次不影响本轮成功，下一轮只入账一次。 */
    public function testNewReportDuringPosting(): void
    {
        $this->publish([7 => [10, 20]]);
        $second = null;
        Event::listen(TransactionCommitting::class, function () use (&$second) {
            if (!$second && $this->traffic->active()) {
                $second = $this->publish([7 => [3, 7]]);
            }
        });
        $this->artisan('traffic:update')->expectsOutput('Pending traffic batches: 1')->assertSuccessful();
        $this->assertSame([$second], $this->other->hkeys(CacheKey::TRAFFIC_PENDING));
        $this->usage(7, 10, 20);
        $this->artisan('traffic:update --inspect')->assertFailed();
        $this->artisan('traffic:update')->assertSuccessful();
        $this->assertSame(0, $this->traffic->pendingCount());
        $this->usage(7, 13, 27);
    }

    /** 读取后正文意外变化时不按旧快照加量或删除新值。 */
    public function testChangedPayloadIsNotPosted(): void
    {
        $id = $this->publish([7 => [10, 20]]);
        $batch = iterator_to_array($this->traffic->pending());
        $this->other->hset(CacheKey::TRAFFIC_PENDING, $id, '{"v":1,"seq":1,"users":{"7":[12,22]}}');
        try {
            $this->traffic->post($batch);
            $this->fail('Stale payload accepted.');
        } catch (RuntimeException $e) {
            $this->assertSame('Traffic batch changed during posting.', $e->getMessage());
        }
        $this->usage(7, 0, 0);
        $this->assertSame(1, $this->traffic->pendingCount());
    }

    /** 只读核对区分普通积压、未决事务和已确认重投，不改动尝试次数或正文。 */
    public function testInspectionSeparatesPendingRecoveryAndCleanup(): void
    {
        $a = $this->publish([7 => [10, 20]]);
        $b = $this->publish([8 => [3, 7]]);
        $c = $this->publish([7 => [1, 2]]);
        $this->traffic->complete([$c => 3]);
        $this->traffic->publish($c, 3, [7 => [1, 2]]);
        $this->traffic->attempt($a);
        $this->traffic->prepare([$a => 1], 7, [0, 0], [10, 20]);
        $active = $this->traffic->active();
        $pending = $this->other->hgetall(CacheKey::TRAFFIC_PENDING);

        $this->artisan('traffic:update --inspect -v')
            ->expectsOutput("Batch {$a} seq=1 attempt=1 upload=10 download=20 recovering")
            ->expectsOutput("Batch {$b} seq=2 attempt=0 upload=3 download=7 pending")
            ->expectsOutput("Batch {$c} seq=3 attempt=0 upload=1 download=2 cleanup")
            ->expectsOutput('Pending: 1, upload: 3, download: 7')
            ->expectsOutput('Recovering: 1, upload: 10, download: 20')
            ->expectsOutput('Cleanup: 1, upload: 1, download: 2')
            ->assertFailed();
        $this->assertSame($active, $this->traffic->active());
        $this->assertSame($pending, $this->other->hgetall(CacheKey::TRAFFIC_PENDING));
        $this->assertSame(2, $this->traffic->attempt($a));
        $this->assertSame(1, $this->traffic->attempt($b));
        $this->usage(7, 0, 0);
        $this->usage(8, 0, 0);
    }

    /** 默认调度也记录曾失败批次的最终确认，首次成功的正常批次无需逐条写日志。 */
    public function testScheduledRetryLogsFinalResult(): void
    {
        $log = new TestHandler();
        Log::channel('daily')->getLogger()->pushHandler($log);
        $id = $this->publish([7 => [10, 20]]);
        $this->failTrafficConnection();
        $other = $this->publish([8 => [3, 7]]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->assertTrue($log->hasErrorThatContains("Batch {$id} seq=1 attempt=1"));
        $this->assertTrue($log->hasInfoThatContains("Batch {$id} seq=1 attempt=2 upload=10 download=20 confirmed"));
        $this->assertFalse($log->hasInfoThatContains($other));
        $this->assertSame(0, $this->traffic->pendingCount());
        $this->usage(7, 10, 20);
        $this->usage(8, 3, 7);
    }

    /** 拒绝连接不消耗待处理量，恢复连接后按原身份执行。 */
    public function testUnavailableDatabaseAndReconnect(): void
    {
        $id = $this->publish([7 => [10, 20]]);
        $this->failTrafficConnection();
        $this->artisan('traffic:update -v')->expectsOutputToContain("Batch {$id} seq=1 attempt=2")->assertSuccessful();
        $this->usage(7, 10, 20);
    }

    /** 暂时指向不存在的私有套接字，命令失败后恢复原连接配置。 */
    private function failTrafficConnection(): void
    {
        $config = config('database.connections.traffic');
        config(['database.connections.traffic.unix_socket' => getenv('TEST_REDIS_SOCKET') . '.absent']);
        DB::purge('traffic');
        try {
            $this->artisan('traffic:update')->assertFailed();
            $this->assertSame(1, $this->traffic->pendingCount());
        } finally {
            config(['database.connections.traffic' => $config]);
            DB::purge('traffic');
        }
    }
}
