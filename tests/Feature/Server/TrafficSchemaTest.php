<?php

namespace Tests\Feature\Server;

use App\Console\Commands\V2boardUpdate;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TrafficDatabaseTestCase;

#[Group('mysql')]
class TrafficSchemaTest extends TrafficDatabaseTestCase
{
    /** 执行真实升级命令，隔离配置缓存和 Horizon，确保失败时不重启队列。 */
    private function runUpdate(bool $success): void
    {
        Artisan::shouldReceive('call')->with('config:cache')->once()->andReturn(0);
        Artisan::shouldReceive('call')->with('horizon:terminate')->times($success ? 1 : 0)->andReturn(0);

        $command = new V2boardUpdate();
        $command->setLaravel($this->app);
        $output = new BufferedOutput();
        $status = $command->run(new ArrayInput([]), $output);
        $message = $output->fetch();
        $this->assertSame($success ? 0 : 1, $status, $message);
        $this->assertSame($success, str_contains($message, '更新完毕'));
    }

    /** 新安装及升级时新建的统计表均需具备完整的节点日键和宽主键。 */
    private function assertTrafficSchema(): void
    {
        $columns = array_column(Schema::getColumns('v2_stat_user'), null, 'name');
        $this->assertSame('bigint', $columns['id']['type_name']);
        $this->assertStringContainsString('unsigned', $columns['id']['type']);
        $this->assertTrue($columns['id']['auto_increment']);
        $this->assertArrayNotHasKey('is_node_detail', $columns);
        $indexes = array_column(Schema::getIndexes('v2_stat_user'), null, 'name');
        $this->assertTrue($indexes['user_node_daily']['unique']);
        $this->assertSame(['user_id', 'record_at', 'server_type', 'server_id', 'server_rate'],
            $indexes['user_node_daily']['columns']);
        $this->assertSame(['record_at'], $indexes['record_at']['columns']);
        $this->assertCount(2, array_filter($indexes, fn ($index) => $index['unique']));

        $name = array_column(Schema::getColumns('v2_server_v2node'), null, 'name')['node_name'];
        $this->assertTrue($name['nullable']);
        $this->assertSame('varchar(255)', $name['type']);
        $this->assertStringStartsWith('utf8mb4_', $name['collation']);
    }

    /** 升级遇到尚未建表的数据库时，直接创建目标结构。 */
    public function testUpdateCreatesMissingTables(): void
    {
        $this->runUpdate(true);
        $this->assertTrafficSchema();
    }

    /** 新装与升级使用相同的重置序号，重复升级不覆盖已有序号和流量。 */
    public function testUpgradePreservesUserResetSequence(): void
    {
        $this->installSchema();
        $this->loginTrafficUser();
        $user = DB::table('v2_user')->where('id', 7);
        $this->assertSame(0, $user->value('traffic_reset_seq'));
        $user->update(['u' => 10, 'd' => 20]);
        DB::statement('ALTER TABLE v2_user DROP COLUMN traffic_reset_seq');
        $this->runUpdate(true);
        $this->assertSame(0, $user->value('traffic_reset_seq'));
        $user->update(['traffic_reset_seq' => 4294967296]);
        $this->runUpdate(true);
        $this->assertSame(4294967296, $user->value('traffic_reset_seq'));
        $this->assertSame(10, $user->value('u'));
        $this->assertSame(20, $user->value('d'));
    }

    /** 同名列类型不符合要求时阻止重启消费者。 */
    public function testRejectsIncompatibleResetSequence(): void
    {
        $this->installSchema();
        DB::statement('ALTER TABLE v2_user MODIFY traffic_reset_seq INT UNSIGNED NOT NULL DEFAULT 0');
        $this->runUpdate(false);
    }

    /** 重复升级及旧汇总过期后升级都不能重新划分节点归属。 */
    public function testUpgradePreservesTrafficAfterCutover(): void
    {
        $this->installSchema();
        $this->assertTrafficSchema();
        DB::statement('ALTER TABLE v2_server_v2node DROP COLUMN node_name');
        $this->insertTraffic();
        $rows = DB::table('v2_stat_user')->orderBy('id');
        $before = $rows->get()->all();
        $this->runUpdate(true);
        $this->assertTrafficSchema();
        $this->runUpdate(true);
        $this->assertEquals($before, $rows->get()->all());

        DB::table('v2_stat_user')->where('server_id', 0)->delete();
        $this->runUpdate(true);
        $this->assertEquals(array_slice($before, 1), $rows->get()->all());
    }

    /** 列举不能直接启用节点统计的旧键、冲突键和不完整表结构。 */
    public static function invalidSchemas(): array
    {
        return [
            'old rate key' => ['DROP INDEX user_node_daily, ADD UNIQUE server_rate_user_id_record_at (server_rate,user_id,record_at)'],
            'old node key' => ['DROP INDEX user_node_daily, ADD UNIQUE server_id_user_id_record_at (server_id,user_id,record_at)'],
            'no daily key' => ['DROP INDEX user_node_daily'],
            'conflicting key' => ['ADD UNIQUE extra_key (user_id,record_at,server_rate)'],
            'wrong order' => ['DROP INDEX user_node_daily, ADD UNIQUE user_node_daily (record_at,user_id,server_type,server_id,server_rate)'],
            'partial key' => ['DROP INDEX user_node_daily, ADD UNIQUE user_node_daily (user_id,record_at,server_type(3),server_id,server_rate)'],
            'narrow id' => ['MODIFY id INT NOT NULL AUTO_INCREMENT'],
            'signed id' => ['MODIFY id BIGINT NOT NULL AUTO_INCREMENT'],
            'no increment' => ['MODIFY id BIGINT UNSIGNED NOT NULL'],
            'missing date index' => ['DROP INDEX record_at'],
            'wrong rate' => ['MODIFY server_rate DECIMAL(10,1) NOT NULL'],
            'narrow traffic counter' => ['MODIFY d INT NOT NULL'],
            'nullable node' => ['MODIFY server_id INT NULL'],
        ];
    }

    /** 结构不兼容时必须在导入脚本前停止并保留原记录。 */
    #[DataProvider('invalidSchemas')]
    public function testRejectsIncompatibleTable(string $alter): void
    {
        $this->installSchema();
        DB::statement('ALTER TABLE v2_server_v2node DROP COLUMN node_name');
        $this->insertTraffic();
        DB::table('v2_stat_user')->where('server_id', '!=', 17)->delete();
        DB::statement('ALTER TABLE v2_stat_user ' . $alter);
        $before = DB::table('v2_stat_user')->get()->all();
        $this->runUpdate(false);
        $this->assertFalse(Schema::hasColumn('v2_server_v2node', 'node_name'));
        $this->assertEquals($before, DB::table('v2_stat_user')->get()->all());
    }

    /** 即使升级脚本忽略了重复列异常，也要阻止错误的公开名结构通过。 */
    public function testRejectsInvalidDisplayNameAfterImport(): void
    {
        $this->installSchema();
        DB::statement('ALTER TABLE v2_server_v2node MODIFY node_name VARCHAR(12) NOT NULL');
        $this->runUpdate(false);
    }
}
