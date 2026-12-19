<?php

namespace Tests\Feature\User;

use App\Models\Order;
use App\Services\CouponService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CouponServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        Schema::create('v2_user', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->bigInteger('expired_at')->nullable();
        });
        Schema::create('v2_plan', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('name');
        });
        DB::table('v2_plan')->insert([
            ['id' => 1, 'name' => 'Weekend TrIaL'],
            ['id' => 2, 'name' => 'Standard'],
        ]);
        Schema::create('v2_order', function (Blueprint $table) {
            $table->integer('user_id');
            $table->integer('plan_id');
            $table->string('period');
            $table->integer('status');
            $table->integer('created_at');
            $table->integer('paid_at')->nullable();
        });
        Schema::create('v2_coupon', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code');
            $table->string('name');
            $table->boolean('show')->default(true);
            $table->integer('type')->default(1);
            $table->integer('value')->default(100);
            $table->integer('started_at')->default(0);
            $table->integer('ended_at');
        });
        foreach (['new' => 'newuser_A', 'old' => 'OldUser_B', 'normal' => 'X_NEWUSER_OLDUSER_'] as $code => $name) {
            DB::table('v2_coupon')->insert(['code' => $code, 'name' => $name, 'ended_at' => time() + 3600]);
        }
    }

    public function testOrdinaryCouponSkipsEligibilityQueries(): void
    {
        $coupon = new CouponService('normal');
        $coupon->setUserId(1);
        $this->expectsDatabaseQueryCount(0);
        $coupon->check();
    }

    public function testRestrictedCouponRequiresAUser(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage(__('Invalid coupon'));
        (new CouponService('new'))->check();
    }

    public static function eligibilityCases(): array
    {
        return [
            // 订单状态、购买至今的秒数、到期时间偏移、新人券资格、老用户券资格
            'never subscribed' => [null, 0, 0, true, false],
            'pending' => [0, 31 * 86400, 0, true, false],
            'activating' => [1, 31 * 86400, 0, true, false],
            'cancelled' => [2, 31 * 86400, 0, true, false],
            'expired but purchased recently' => [3, 20 * 86400, -10 * 86400, false, false],
            'one second short' => [3, 30 * 86400 - 1, 3600, false, false],
            'exactly thirty days' => [3, 30 * 86400, 3600, false, false],
            'over thirty days and active' => [3, 30 * 86400 + 1, 3600, false, true],
            'expired' => [3, 31 * 86400, -3600, false, true],
            'permanent' => [3, 31 * 86400, null, false, true],
            'credited subscription' => [4, 31 * 86400, 0, false, true],
        ];
    }

    #[DataProvider('eligibilityCases')]
    public function testEligibility(?int $status, int $age, ?int $expiry, bool $new, bool $old): void
    {
        DB::table('v2_user')->insert([
            'id' => 1, 'expired_at' => $expiry ? now()->timestamp + $expiry : $expiry,
        ]);
        if ($status !== null) {
            DB::table('v2_order')->insert([
                'user_id' => 1, 'plan_id' => 2, 'period' => 'month_price', 'status' => $status,
                'created_at' => now()->timestamp - $age - 3600,
                'paid_at' => now()->timestamp - $age,
            ]);
        }

        $this->assertEligibility('new', $new);
        $this->assertEligibility('old', $old);
    }

    #[TestWith([0, 'deposit', false])]
    #[TestWith([1, 'month_price', false])]
    #[TestWith([2, 'reset_price', false])]
    #[TestWith([7, 'year_price', true])]
    #[TestWith([24, 'month_price', true])]
    public function testSubscriptionHistory(int $planId, string $period, bool $hasPurchased): void
    {
        DB::table('v2_user')->insert(['id' => 1, 'expired_at' => now()->subDays(8)->timestamp]);
        DB::table('v2_order')->insert([
            'user_id' => 1, 'plan_id' => $planId, 'period' => $period, 'status' => 3,
            'created_at' => now()->subDays(31)->timestamp,
        ]);

        $this->assertEligibility('new', !$hasPurchased);
        $this->assertEligibility('old', $hasPurchased);
    }

    public function testTrialDoesNotOverrideRegularSubscriptionHistory(): void
    {
        DB::table('v2_user')->insert(['id' => 1, 'expired_at' => now()->addDay()->timestamp]);
        DB::table('v2_order')->insert([
            'user_id' => 1, 'plan_id' => 1, 'period' => 'month_price', 'status' => 4,
            'created_at' => now()->subDays(60)->timestamp,
        ]);
        $this->assertEligibility('new', true);
        $this->assertEligibility('old', false);

        DB::table('v2_order')->insert([
            'user_id' => 1, 'plan_id' => 2, 'period' => 'year_price', 'status' => 3,
            'created_at' => now()->subDays(5)->timestamp,
        ]);
        $this->assertEligibility('new', false);
        $this->assertEligibility('old', false);

        $this->travel(26)->days();
        $this->assertEligibility('old', true);
    }

    public function testRecentRenewalDoesNotRestartTheThirtyDayWait(): void
    {
        DB::table('v2_user')->insert(['id' => 1, 'expired_at' => now()->addMonth()->timestamp]);
        DB::table('v2_order')->insert([
            'user_id' => 1, 'plan_id' => 2, 'period' => 'month_price', 'status' => 3,
            'created_at' => now()->subDays(40)->timestamp, 'paid_at' => now()->subDays(40)->timestamp,
        ]);
        DB::table('v2_order')->insert([
            'user_id' => 1, 'plan_id' => 2, 'period' => 'month_price', 'status' => 3,
            'created_at' => now()->subDay()->timestamp, 'paid_at' => null,
        ]);

        $this->assertEligibility('old', true);
        $this->assertEligibility('new', false);
    }

    private function assertEligibility(string $code, bool $allowed): void
    {
        $coupon = new CouponService($code);
        $coupon->setUserId(1);
        $order = new Order();
        $order->user_id = 1;
        $order->plan_id = 2;
        $order->period = 'month_price';
        $order->total_amount = 500;
        foreach (['check', 'use'] as $action) {
            try {
                if ($action === 'check') {
                    $coupon->check();
                } else {
                    $this->assertTrue($coupon->use($order));
                    $this->assertSame(100, $order->discount_amount);
                }
                $this->assertTrue($allowed, "$code coupon should be rejected by $action");
            } catch (HttpException $e) {
                $this->assertFalse($allowed, $e->getMessage());
                $message = $code === 'new'
                    ? __('This coupon is only valid for first-time subscribers')
                    : __('This coupon is only valid for returning subscribers.');
                $this->assertSame($message, $e->getMessage());
                $this->assertNull($order->discount_amount);
            }
        }
    }
}
