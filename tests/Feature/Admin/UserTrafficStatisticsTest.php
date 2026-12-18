<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\V1\Admin\StatController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UserTrafficStatisticsTest extends TestCase
{
    private const GIB = 1073741824;

    /** 按安装脚本的唯一索引建立独立的用户统计表。 */
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        Schema::create('v2_stat_user', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->decimal('server_rate', 10, 2);
            $table->bigInteger('u');
            $table->bigInteger('d');
            $table->string('record_type');
            $table->integer('record_at');
            $table->integer('created_at');
            $table->integer('updated_at');
            $table->unique(['server_rate', 'user_id', 'record_at']);
        });
        Schema::create('v2_user', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('email');
        });
    }

    /** 两天的榜单都应先合并全部倍率，再取前十五名，并保留原始上下行字节。 */
    public function testDailyRanksAggregateAllRatesBeforeLimiting(): void
    {
        DB::table('v2_user')->insert(['id' => 31, 'email' => 'alice@example.test']);
        $today = today()->setTime(12, 0);
        $controller = new StatController();

        foreach ([$today->copy()->subDay(), $today] as $day) {
            $base = [
                'record_type' => 'd',
                'record_at' => $day->copy()->startOfDay()->timestamp,
                'created_at' => $day->timestamp,
                'updated_at' => $day->timestamp,
            ];
            $rows = [];
            for ($id = 1; $id <= 30; $id++) {
                $rows[] = $base + ['user_id' => $id, 'server_rate' => 1, 'u' => 0, 'd' => 3 * self::GIB];
            }
            $rows[] = $base + ['user_id' => 31, 'server_rate' => 1, 'u' => self::GIB, 'd' => 0];
            $rows[] = $base + ['user_id' => 31, 'server_rate' => 1.5, 'u' => 0, 'd' => 2 * self::GIB];
            DB::table('v2_stat_user')->insert($rows);
        }

        foreach ([$controller->getUserTodayRank(), $controller->getUserLastRank()] as $result) {
            $rows = $result['data'];
            $this->assertCount(15, $rows);
            $this->assertSame(31, $rows[0]['user_id']);
            $this->assertSame('alice@example.test', $rows[0]['email']);
            $this->assertSame(self::GIB, $rows[0]['u']);
            $this->assertSame(2 * self::GIB, $rows[0]['d']);
            $this->assertEquals(4, $rows[0]['total']);
            $this->assertSame('null', $rows[1]['email']);
            $this->assertEquals(3, $rows[1]['total']);
        }
    }
}
