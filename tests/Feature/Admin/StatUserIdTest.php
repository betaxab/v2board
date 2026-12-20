<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\V1\Admin\StatController;
use App\Models\StatUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TrafficDatabaseTestCase;

#[Group('mysql')]
class StatUserIdTest extends TrafficDatabaseTestCase
{
    /** 跨过旧 INT 上限后，统计主键仍能自增且不改变节点和用户 ID 类型。 */
    public function testIncrementPastSignedIntLimit(): void
    {
        $this->installSchema();
        DB::statement('ALTER TABLE v2_stat_user AUTO_INCREMENT = 2147483647');
        $this->insertTraffic();

        $rows = StatUser::orderBy('id')->get();
        $this->assertTrue($rows->first()->getIncrementing());
        $this->assertSame(['2147483647', '2147483648', '2147483649'], $rows->modelKeys());
        $this->assertSame(7, $rows[1]->user_id);
        $this->assertSame(17, $rows[1]->server_id);
    }

    /** 分别核对直接查询、模型与管理接口的完整无符号主键及数值顺序。 */
    public function testUnsignedIdsSurviveSerialization(): void
    {
        $this->installSchema();
        $ids = ['9', '10', '2147483648', '9007199254740993', '9223372036854775808', '18446744073709551615'];
        foreach ($ids as $i => $id) {
            DB::table('v2_stat_user')->insert([
                'id' => $id, 'user_id' => 7, 'server_id' => 17, 'server_type' => 'v2node',
                'server_rate' => '1.00', 'u' => 10, 'd' => 20, 'record_type' => 'd',
                'record_at' => 1700000000 - $i * 86400, 'created_at' => 1, 'updated_at' => 1,
            ]);
        }

        $rawIds = DB::table('v2_stat_user')->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id);
        $this->assertSame($ids, $rawIds->all());
        $this->assertSame($ids, StatUser::orderBy('id')->get()->modelKeys());

        $result = (new StatController())->getStatUser(new Request(['user_id' => 7]));
        $json = response()->json($result)->getData(true);
        $this->assertSame(count($ids), $json['total']);
        $this->assertSame($ids, array_column($json['data'], 'id'));
        $this->assertSame(7, $json['data'][0]['user_id']);
        $this->assertSame(17, $json['data'][0]['server_id']);
    }

    /** 验证旧汇总与节点行各计一次，查询指定用户时排除其他用户。 */
    public function testLegacyTrafficIsCountedOnce(): void
    {
        $this->travelTo(today()->setTime(12, 0));
        $this->installSchema();
        $this->insertTraffic();
        $other = DB::table('v2_stat_user')->first();
        unset($other->id);
        $other->user_id = 8;
        DB::table('v2_stat_user')->insert((array) $other);

        $controller = new StatController();
        $result = $controller->getStatUser(new Request(['user_id' => 7]));
        $this->assertSame(3, $result['total']);
        $this->assertSame([0, 17, 23], $result['data']->pluck('server_id')->sort()->values()->all());
        $this->assertSame('legacy', $result['data']->firstWhere('server_id', 0)->server_type);

        $rank = $controller->getUserTodayRank()['data'][0];
        $this->assertSame(7, $rank['user_id']);
        $this->assertSame(70, $rank['u']);
        $this->assertSame(300, $rank['d']);
        $this->assertEquals(370 / 1073741824, $rank['total']);
    }

    /** 原管理接口仍要求明确指定用户。 */
    public function testUserIdIsRequired(): void
    {
        $this->expectException(ValidationException::class);
        (new StatController())->getStatUser(new Request());
    }
}
