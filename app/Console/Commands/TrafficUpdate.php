<?php

namespace App\Console\Commands;

use App\Utils\TrafficBatch;
use App\Utils\TrafficPosting;
use Brick\Math\BigInteger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use OverflowException;
use Throwable;
use UnexpectedValueException;

class TrafficUpdate extends Command
{
    protected $signature = 'traffic:update {--inspect : Inspect pending traffic without posting}';
    protected $description = '流量更新任务';

    /** 每次先收尾未确认事务，再按上报数和用户数限制单笔事务。 */
    public function handle(): int
    {
        try {
            if ($this->option('inspect')) {
                return $this->inspect();
            }
            TrafficBatch::sequence();
            if (Redis::exists('v2board_upload_traffic') || Redis::exists('v2board_download_traffic')) {
                $this->error('Legacy traffic must be drained before posting.');
                return self::FAILURE;
            }

            TrafficPosting::recover();
            TrafficPosting::recoverResets();
            $group = [];
            $size = 0;
            $failed = false;
            $invalid = function (string $id) use (&$failed) {
                $this->error("Invalid traffic batch: {$id}");
                $failed = true;
            };
            foreach (TrafficBatch::pending(invalid: $invalid) as $id => $batch) {
                $count = count($batch['users']);
                if ($group && ($size + $count > 10000 || count($group) >= 16)) {
                    if (!$this->post($group)) {
                        $failed = true;
                    }
                    $group = [];
                    $size = 0;
                }
                $group[$id] = $batch;
                $size += $count;
            }
            if ($group && !$this->post($group)) {
                $failed = true;
            }

            $remaining = TrafficBatch::pendingCount();
            $this->line("Pending traffic batches: {$remaining}");
            return $failed || $remaining ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Traffic update interrupted: ' . class_basename($e));
            return self::FAILURE;
        }
    }

    /** 仅拆分已明确回滚的数据错误，连接异常或提交结果未知时留给自动恢复。 */
    private function post(array $group): bool
    {
        $attempts = [];
        foreach ($group as $id => $batch) {
            $attempts[$id] = TrafficBatch::attempt($id);
        }

        try {
            TrafficPosting::post($group);
        } catch (UnexpectedValueException|OverflowException $e) {
            if (count($group) > 1) {
                $success = true;
                foreach ($group as $id => $batch) {
                    if (!$this->post([$id => $batch])) {
                        $success = false;
                    }
                }
                return $success;
            }
            $this->reportGroup($group, $attempts, class_basename($e));
            return false;
        } catch (Throwable $e) {
            $this->reportGroup($group, $attempts, 'recovering ' . class_basename($e));
            // 提交应答丢失后必须放弃原连接，不在可疑会话中重试。
            DB::purge();
            throw $e;
        }

        if ($this->output->isVerbose()) {
            $this->reportGroup($group, $attempts, 'confirmed');
        }
        return true;
    }

    /** 仅报告批次身份与总量，不打印 SQL、用户或原始上报。 */
    private function reportGroup(array $group, array $attempts, string $result): void
    {
        foreach ($group as $id => $batch) {
            $up = $down = BigInteger::zero();
            foreach ($batch['users'] as [$upload, $download]) {
                $up = $up->plus($upload);
                $down = $down->plus($download);
            }
            $this->line("Batch {$id} seq={$batch['seq']} attempt={$attempts[$id]} upload={$up} download={$down} {$result}");
        }
    }

    /** 切换前只读核对新旧数据，任何方向有剩余量均返回失败。 */
    private function inspect(): int
    {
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
        if ($count || $remaining || $legacy || TrafficBatch::active() || TrafficBatch::resets()) {
            $this->warn('Traffic pending. No usage was posted.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
