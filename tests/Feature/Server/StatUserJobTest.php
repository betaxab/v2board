<?php

namespace Tests\Feature\Server;

use App\Jobs\StatUserJob;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('mysql')]
class StatUserJobTest extends TestCase
{
    /** 仅使用显式指定的 MySQL 测试库，每个用例创建独立的统计表。 */
    protected function setUp(): void
    {
        parent::setUp();
        $url = env('TEST_MYSQL_URL');
        if (!$url) {
            $this->markTestSkipped('Set TEST_MYSQL_URL to run MySQL traffic statistics tests.');
        }

        config([
            'database.default' => 'traffic_test',
            'database.connections.traffic_test' => [
                'url' => $url,
                'strict' => true,
                'engine' => 'InnoDB',
            ],
        ]);
        $connection = DB::connection();
        $connection->setTablePrefix('test_' . bin2hex(random_bytes(6)) . '_');
        Schema::create('v2_stat_user', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->integer('server_id');
            $table->char('server_type', 11);
            $table->decimal('server_rate', 10, 2);
            $table->bigInteger('u');
            $table->bigInteger('d');
            $table->char('record_type', 2);
            $table->integer('record_at');
            $table->integer('created_at');
            $table->integer('updated_at');
            $table->unique(['server_rate', 'user_id', 'record_at']);
        });
        $this->beforeApplicationDestroyed(function () use ($connection) {
            $connection->getSchemaBuilder()->dropIfExists('v2_stat_user');
        });
    }

    /** 同一天同倍率的流量累加，不同倍率和不同日期的流量分别保存。 */
    public function testTrafficAccumulatesByUserRateAndDate(): void
    {
        $this->travelTo(today()->setTime(12, 0));
        $today = today()->timestamp;
        (new StatUserJob([7 => [10, 200]], ['id' => 17, 'rate' => '1'], 'v2node'))->handle();
        (new StatUserJob([7 => [3, 40]], ['id' => 271, 'rate' => '1.00'], 'v2node'))->handle();
        (new StatUserJob([7 => [5, 2]], ['id' => 8, 'rate' => '1.50'], 'v2node'))->handle();
        $this->travel(1)->day();
        (new StatUserJob([7 => [1, 4]], ['id' => 17, 'rate' => '1'], 'v2node'))->handle();

        $this->assertDatabaseCount('v2_stat_user', 3);
        $this->assertDatabaseHas('v2_stat_user', [
            'user_id' => 7, 'record_at' => $today, 'server_rate' => 1, 'u' => 13, 'd' => 240,
        ]);
        $this->assertDatabaseHas('v2_stat_user', [
            'user_id' => 7, 'record_at' => $today, 'server_rate' => 1.5, 'u' => 5, 'd' => 2,
        ]);
        $this->assertDatabaseHas('v2_stat_user', [
            'user_id' => 7, 'record_at' => today()->timestamp, 'server_rate' => 1, 'u' => 1, 'd' => 4,
        ]);
    }

    /** 同倍率节点只累加流量，保留首次写入的节点信息。 */
    public function testSameRateTrafficPreservesFirstServerInfo(): void
    {
        (new StatUserJob([7 => [10, 200]], ['id' => 17, 'rate' => '1'], 'vmess'))->handle();
        (new StatUserJob([7 => [3, 40]], ['id' => 271, 'rate' => '1.00'], 'trojan'))->handle();

        $this->assertDatabaseCount('v2_stat_user', 1);
        $this->assertDatabaseHas('v2_stat_user', [
            'user_id' => 7, 'server_id' => 17, 'server_type' => 'vmess', 'u' => 13, 'd' => 240,
        ]);
    }

    /** 第 501 条数据违反非空约束时，第一批的 500 条记录也必须回滚。 */
    public function testFailedBatchRollsBackAllChunks(): void
    {
        $traffic = array_fill(1, 500, [1, 2]);
        $traffic[501] = [null, 2];
        try {
            (new StatUserJob($traffic, ['id' => 1, 'rate' => 1], 'v2node'))->handle();
            $this->fail('Expected the second batch to fail.');
        } catch (QueryException $e) {
            $this->assertSame(1048, $e->errorInfo[1]);
        }
        $this->assertDatabaseCount('v2_stat_user', 0);
    }
}
