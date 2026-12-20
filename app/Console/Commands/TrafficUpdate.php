<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Utils\TrafficBatch;
use Brick\Math\BigInteger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class TrafficUpdate extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'traffic:update';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '流量更新任务';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        // 数据库确认接入前，隔离模式只核对待处理数据。
        if (config('queue.traffic_batches', false)) {
            return $this->inspectBatches();
        }

        ini_set('memory_limit', -1);
        if (Redis::exists('traffic_reset_lock')) {
            return;
        }
        $uploads = Redis::hgetall('v2board_upload_traffic');
        Redis::del('v2board_upload_traffic');
        $downloads = Redis::hgetall('v2board_download_traffic');
        Redis::del('v2board_download_traffic');
        if (empty($uploads) && empty($downloads)) {
            return;
        }

        $users = User::whereIn('id', array_keys($downloads))->get(['id', 'u', 'd']);
        $time = time();
        $casesU = [];
        $casesD = [];
        $idList = [];

        foreach ($users as $user) {
            $upload = $uploads[$user->id] ?? 0;
            $download = $downloads[$user->id] ?? 0;

            $casesU[] = "WHEN {$user->id} THEN " . ($user->u + $upload);
            $casesD[] = "WHEN {$user->id} THEN " . ($user->d + $download);
            $idList[] = $user->id;
        }
        $idListStr = implode(',', $idList);
        $casesUStr = implode(' ', $casesU);
        $casesDStr = implode(' ', $casesD);
        $sql = "UPDATE v2_user SET u = CASE id {$casesUStr} END, d = CASE id {$casesDStr} END, t = {$time}, updated_at = {$time} WHERE id IN ({$idListStr})";
        try {
            DB::beginTransaction();
            DB::statement($sql);
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('流量更新失败: ' . $e->getMessage());
            return;
        }
    }

    /** 分开汇总待确认批次和旧哈希，只有两者都为空时才报告排空。 */
    private function inspectBatches(): int
    {
        try {
            $count = 0;
            $up = $down = BigInteger::zero();
            foreach (TrafficBatch::pending() as $batch) {
                $count++;
                foreach ($batch['users'] as [$upload, $download]) {
                    $up = $up->plus($upload);
                    $down = $down->plus($download);
                }
            }
            $remaining = TrafficBatch::pendingCount();
            $this->line("Batches: {$count}, upload: {$up}, download: {$down}, pending: {$remaining}");

            $legacy = 0;
            $up = $down = BigInteger::zero();
            foreach (TrafficBatch::legacy() as [$upload, $download]) {
                $legacy++;
                $up = $up->plus($upload);
                $down = $down->plus($download);
            }
            $this->line("Legacy users: {$legacy}, upload: {$up}, download: {$down}");
        } catch (\LengthException) {
            $this->error('Traffic inspection incomplete: scan limit reached.');
            return self::FAILURE;
        } catch (\Throwable) {
            $this->error('Traffic inspection failed. No data was removed.');
            return self::FAILURE;
        }

        if ($count || $remaining || $legacy) {
            $this->warn('Traffic pending. No usage was posted.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
