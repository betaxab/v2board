<?php

namespace Tests\Feature\User;

use App\Http\Controllers\V1\Admin\GiftcardController;
use App\Http\Controllers\V1\Admin\UserController;
use App\Http\Middleware\User as UserMiddleware;
use App\Models\Giftcard;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use App\Services\UserService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TrafficPostingTestCase;

#[Group('mysql')]
#[Group('redis')]
class TrafficCycleTest extends TrafficPostingTestCase
{
    private UserService $users;

    /** 两名用户共享同一批上报，只有用户七执行周期变更。 */
    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new UserService();
        $this->withoutMiddleware(UserMiddleware::class);
        DB::table('v2_plan')->insert([
            'id' => 2, 'name' => 'Monthly', 'group_id' => 1, 'transfer_enable' => 1,
            'reset_traffic_method' => 1, 'created_at' => 1, 'updated_at' => 1,
        ]);
        $this->freezeTime();
    }

    /** 同秒接受的 A 最后才入队，重置的提交与回滚决定最终归属。 */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testDelayedBatchAcrossReset(bool $commit): void
    {
        User::whereKey(7)->update(['plan_id' => 2]);
        $a = $this->traffic->nextSequence();
        DB::beginTransaction();
        $user = $this->traffic->lock(7);
        OrderService::recordTrafficReset($user, OrderService::TYPE_AUTO_RESET);
        $this->traffic->reset($user);
        $user->save();
        $commit ? DB::commit() : DB::rollBack();

        $this->publish([7 => [3, 7], 8 => [3, 7]]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->traffic->publish((string) Str::uuid(), $a, [7 => [10, 20], 8 => [10, 20]]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, $commit ? 3 : 13, $commit ? 7 : 27);
        $this->usage(8, 13, 27);
        $this->assertSame($commit ? 2 : 0, User::findOrFail(7)->traffic_reset_seq);
        $this->assertSame(0, User::findOrFail(8)->traffic_reset_seq);
    }

    /** 已提交的判定行必须在清零前完成确认，不能让同批其他用户重复扣量。 */
    public function testEditResolvesLostCommitBeforeZeroing(): void
    {
        $id = $this->publish([7 => [10, 20], 8 => [10, 20]]);
        DB::table('v2_user')->update(['u' => 10, 'd' => 20]);
        $this->traffic->prepare([$id => 1], 7, [0, 0], [10, 20]);
        $this->users->update(User::find(7), ['u' => 0, 'd' => 0]);
        $this->assertTrue($this->traffic->completed(1));
        $this->publish([7 => [3, 7], 8 => [3, 7]]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 3, 7);
        $this->usage(8, 13, 27);
    }

    /** 普通编辑、单向输入和明确清零分别使用锁内的最新值。 */
    public function testPartialAdminAndStaffEdit(): void
    {
        $old = User::find(7);
        DB::table('v2_user')->where('id', 7)->update(['u' => 15, 'd' => 1]);
        $this->users->update($old, ['remarks' => 'updated']);
        $this->usage(7, 15, 1);
        $this->users->update($old, ['u' => 0]);
        $this->usage(7, 0, 1);
        $this->assertSame(0, $this->traffic->sequence());
        $this->users->update($old, ['d' => 0]);
        $this->users->update($old, ['d' => 0]);
        $this->assertSame(1, $this->traffic->sequence());
        $this->usage(7, 0, 0);
    }

    /** 经实际管理员接口保存，确认未发送方向不覆盖已入账字节。 */
    public function testAdminRequestOmitsUneditedUsage(): void
    {
        $path = str_replace('/stat/getNodeTraffic', '/user/update', $this->loginTrafficAdmin());
        User::whereKey(7)->update(['u' => 11, 'd' => 17]);
        $data = ['id' => 7, 'email' => 'test7@example.test', 'is_admin' => 0, 'is_staff' => 0, 'banned' => 0];
        $this->postJson($path, $data + ['remarks' => 'edited'])->assertOk();
        $this->usage(7, 11, 17);
        $this->postJson($path, $data + ['u' => 0])->assertOk();
        $this->usage(7, 0, 17);
        $this->postJson($path, $data + ['d' => 0])->assertOk();
        $this->usage(7, 0, 0);
        $this->assertSame(1, $this->traffic->sequence());
    }

    /** 提前开启只在达到门槛时生效，旧量不回灌，新量照常入账。 */
    public function testEarlyCycleThreshold(): void
    {
        config(['v2board.allow_new_period' => 1]);
        User::whereKey(7)->update(['plan_id' => 2, 'expired_at' => time() + 100 * 86400, 'u' => 89]);
        $this->publish([7 => [10, 20]]);
        $input = ['user' => ['id' => 7]];
        $this->postJson('/api/v1/user/newPeriod', $input)->assertStatus(500);
        $this->assertSame(1, $this->traffic->sequence());
        User::whereKey(7)->update(['u' => 90]);
        $this->postJson('/api/v1/user/newPeriod', $input)->assertOk();
        $this->publish([7 => [3, 7]]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 3, 7);
        $this->assertSame(1, Order::where('type', OrderService::TYPE_NEW_PERIOD)->count());
    }

    /** 自动重置时用量已为零也有同事务订单，重复运行不改变边界。 */
    public function testScheduledResetAtZero(): void
    {
        $this->travelTo(now()->startOfMonth());
        config(['v2board.reset_traffic_method' => 2]);
        DB::table('v2_plan')->where('id', 2)->update(['reset_traffic_method' => 0]);
        User::whereKey(7)->update(['plan_id' => 2, 'expired_at' => time() + 8640000]);
        $this->publish([7 => [10, 20]]);
        $this->artisan('reset:traffic')->assertSuccessful();
        $this->artisan('reset:traffic')->assertSuccessful();
        $this->assertSame(2, $this->traffic->sequence());
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 0, 0);
        $this->assertDatabaseCount('v2_order', 1);
    }

    /** 重置包、套餐事件、未清零续费及连续重置采用同一判定。 */
    public function testOrderEffectsAreAppliedOnlyOnce(): void
    {
        User::whereKey(7)->update(['plan_id' => 2, 'expired_at' => now()->addDays(5)->timestamp]);
        $this->publish([7 => [10, 20]]);
        $this->openOrder(2, 'month_price');
        $this->assertSame(1, $this->traffic->sequence());
        config(['v2board.new_order_event_id' => 1]);
        $this->openOrder(1, 'month_price');
        $this->assertSame(2, $this->traffic->sequence());
        $this->publish([7 => [3, 7]]);
        $this->openOrder(4, 'reset_price');
        $this->assertSame(4, $this->traffic->sequence());
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 0, 0);
        $this->assertSame(4, User::findOrFail(7)->traffic_reset_seq);
    }

    /** 模拟队列重投，同一订单仅允许开通一次。 */
    private function openOrder(int $type, string $period): void
    {
        $order = Order::create([
            'user_id' => 7, 'plan_id' => 2, 'type' => $type, 'period' => $period,
            'trade_no' => (string) Str::uuid(), 'total_amount' => 0, 'status' => 1,
        ]);
        $service = new OrderService($order);
        $service->open();
        $service->open();
        $this->assertSame(3, (int) $order->fresh()->status);
    }

    /** 创建可供多个用户兑换的流量重置卡。 */
    private function resetGiftcard(): Giftcard
    {
        return Giftcard::create([
            'name' => 'reset', 'code' => 'sample', 'type' => 4,
            'started_at' => 1, 'ended_at' => time() + 60,
        ]);
    }

    /** 用户用量为零时，删除已兑换的卡片也不会丢失周期边界。 */
    #[TestWith([4])]
    #[TestWith([5])]
    public function testGiftcardDeletionProtectsZeroUsage(int $type): void
    {
        $id = DB::table('v2_giftcard')->insertGetId([
            'name' => 'reset', 'code' => 'sample', 'type' => $type, 'value' => 1,
            'plan_id' => 2, 'created_at' => 1, 'updated_at' => 1,
            'used_user_ids' => json_encode(json_encode([8])),
        ]);
        $this->publish([7 => [10, 20]]);
        $input = ['user' => ['id' => 7], 'giftcard' => 'sample'];
        $this->postJson('/api/v1/user/redeemgiftcard', $input)->assertOk();
        $this->assertEquals([8, 7], json_decode(DB::table('v2_giftcard')->value('used_user_ids'), true));
        (new GiftcardController())->drop(new Request(['id' => $id]));
        $this->assertSame(2, User::findOrFail(7)->traffic_reset_seq);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 0, 0);
    }

    /** 同卡一人兑换失败、一人成功，删卡只需锁定卡片，用户周期分别随事务生效。 */
    public function testGiftcardResetFollowsRedemptionTransaction(): void
    {
        $card = $this->resetGiftcard();
        $this->publish([7 => [10, 20], 8 => [10, 20]]);
        Giftcard::saving(fn ($giftcard) => !in_array(8, $giftcard->redemptions()));
        $this->postJson('/api/v1/user/redeemgiftcard', [
            'user' => ['id' => 8], 'giftcard' => 'sample',
        ])->assertStatus(500);
        $this->postJson('/api/v1/user/redeemgiftcard', [
            'user' => ['id' => 7], 'giftcard' => 'sample',
        ])->assertOk();
        $this->assertSame(0, User::findOrFail(8)->traffic_reset_seq);
        $this->assertSame(3, User::findOrFail(7)->traffic_reset_seq);

        $locks = [];
        DB::listen(function ($query) use (&$locks) {
            if (str_contains($query->sql, 'for update')) {
                $locks[] = $query->sql;
            }
        });
        (new GiftcardController())->drop(new Request(['id' => $card->id]));
        $this->assertCount(1, $locks);
        $this->assertStringContainsString('v2_giftcard', $locks[0]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 0, 0);
        $this->usage(8, 10, 20);
    }

    /** 重置提交后应答丢失，重新连接后直接按数据库序号区分新旧上报。 */
    public function testLostResetReplyKeepsCommittedCycle(): void
    {
        User::whereKey(7)->update(['u' => 10, 'd' => 20]);
        $this->publish([7 => [1, 2]]);
        $armed = true;
        Event::listen(TransactionCommitted::class, function () use (&$armed) {
            if ($armed) {
                $armed = false;
                throw new \RuntimeException('Lost reset reply');
            }
        });
        try {
            $this->users->update(User::findOrFail(7), ['u' => 0, 'd' => 0]);
            $this->fail('Expected a lost commit reply.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Lost reset reply', $e->getMessage());
        }
        DB::purge('traffic');
        $this->assertSame(2, User::findOrFail(7)->traffic_reset_seq);
        $this->usage(7, 0, 0);
        $this->publish([7 => [3, 7]]);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 3, 7);
        $this->assertSame(0, $this->other->exists('v2board_traffic_boundaries', 'v2board_traffic_resets'));
    }

    /** 普通用户资料不能设置或暴露内部重置序号。 */
    public function testResetSequenceIsInternal(): void
    {
        $user = User::findOrFail(7);
        $this->users->update($user, ['remarks' => 'edited', 'traffic_reset_seq' => 99]);
        $user->refresh();
        $this->assertSame(0, $user->traffic_reset_seq);
        $this->assertArrayNotHasKey('traffic_reset_seq', $user->toArray());
    }

    /** 全局序号落后于已提交周期时保留批次，不能误当作旧量清理或覆盖周期。 */
    public function testRegressedSequencePreservesBatchAndReset(): void
    {
        User::whereKey(7)->update(['traffic_reset_seq' => 10, 'u' => 3, 'd' => 7]);
        $this->publish([7 => [10, 20]]);
        $this->artisan('traffic:update')->assertFailed();
        $this->assertSame(1, $this->traffic->pendingCount());
        $this->assertFalse($this->traffic->completed(1));

        try {
            $this->users->update(User::findOrFail(7), ['u' => 0, 'd' => 0]);
            $this->fail('Reset sequence went backwards.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Traffic reset sequence went backwards.', $e->getMessage());
        }
        $this->assertSame(10, User::findOrFail(7)->traffic_reset_seq);
        $this->usage(7, 3, 7);
    }

    /** 通过实际管理接口或清理命令删除符合条件的用户七。 */
    private function deleteUserSeven(string $mode): void
    {
        User::whereKey(7)->update(['transfer_enable' => 0, 'expired_at' => 0]);
        $controller = new UserController();
        match ($mode) {
            'single' => $controller->delUser(new Request(['id' => 7])),
            'batch' => $controller->allDel(new Request(['filter' => [['key' => 'id', 'condition' => '=', 'value' => 7]]])),
            'command' => $this->artisan('clear:user')->assertSuccessful(),
        };
        $this->assertNull(User::find(7));
    }

    /** 三类删除入口在删用户前都必须完成入账判定。 */
    #[TestWith(['single'])]
    #[TestWith(['batch'])]
    #[TestWith(['command'])]
    public function testDeletionConfirmsActiveGroup(string $mode): void
    {
        $log = new TestHandler();
        Log::channel('daily')->getLogger()->pushHandler($log);
        $id = $this->publish([7 => [10, 20], 8 => [10, 20]]);
        User::query()->update(['u' => 10, 'd' => 20]);
        $this->traffic->prepare([$id => 1], 7, [0, 0], [10, 20]);
        $this->deleteUserSeven($mode);
        $this->assertTrue($log->hasInfoThatContains("Recovered batch {$id} seq=1 result=confirmed"));
        $this->assertTrue($this->traffic->completed(1));
        $this->assertNull($this->traffic->active());
        $this->usage(8, 10, 20);
    }

    /** 删除前已接收的上报即使迟到或经历回滚，仍须给其余用户恰好入账一次。 */
    #[TestWith(['single', 'queued'])]
    #[TestWith(['single', 'pending'])]
    #[TestWith(['single', 'rollback'])]
    #[TestWith(['batch', 'queued'])]
    #[TestWith(['batch', 'pending'])]
    #[TestWith(['batch', 'rollback'])]
    #[TestWith(['command', 'queued'])]
    #[TestWith(['command', 'pending'])]
    #[TestWith(['command', 'rollback'])]
    public function testDeletionPreservesOtherUsers(string $mode, string $stage): void
    {
        $id = (string) Str::uuid();
        $seq = $this->traffic->nextSequence();
        $users = [7 => [10, 20], 8 => [10, 20]];
        if ($stage !== 'queued') {
            $this->traffic->publish($id, $seq, $users);
        }
        if ($stage === 'rollback') {
            $armed = true;
            Event::listen(TransactionCommitting::class, function () use (&$armed) {
                if ($armed && $this->traffic->active()) {
                    $armed = false;
                    throw new \RuntimeException('Lost reply');
                }
            });
            $this->artisan('traffic:update')->assertFailed();
            $this->assertSame(7, $this->traffic->active()['user']);
            $this->usage(8, 0, 0);
        }

        $this->deleteUserSeven($mode);
        $this->assertNull($this->traffic->active());
        $this->publish([8 => [3, 7]]);
        if ($stage === 'queued') {
            $this->artisan('traffic:update')->assertSuccessful();
            $this->traffic->publish($id, $seq, $users);
        }
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(8, 13, 27);
        $this->assertTrue($this->traffic->completed($seq));
        $this->traffic->publish($id, $seq, $users);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(8, 13, 27);
        $this->assertSame(0, $this->traffic->pendingCount());
    }

    /** 删除回滚后，仍存在的用户必须照常扣量。 */
    public function testRolledBackDeletionKeepsBothUsers(): void
    {
        $this->publish([7 => [10, 20], 8 => [10, 20]]);
        DB::beginTransaction();
        $this->deleteUserSeven('single');
        DB::rollBack();
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(7, 10, 20);
        $this->usage(8, 10, 20);
    }

    /** 删除后节点仍上报旧用户时，同批现存用户只入账一次。 */
    public function testReportsAfterDeletionSkipMissingUsers(): void
    {
        $this->deleteUserSeven('single');
        $users = [7 => [1, 2], 8 => [10, 20]];
        $id = $this->publish($users);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(8, 10, 20);
        $this->assertTrue($this->traffic->completed(1));

        $this->traffic->publish($id, 1, $users);
        $this->artisan('traffic:update')->assertSuccessful();
        $this->usage(8, 10, 20);
        $this->assertSame(0, $this->traffic->pendingCount());
    }
}
