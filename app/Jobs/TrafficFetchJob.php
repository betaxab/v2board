<?php

namespace App\Jobs;

use App\Utils\TrafficBatch;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $data;
    protected $server;
    protected $protocol;
    private ?string $batchId = null;
    private ?int $sequence = null;

    public $tries = 3;
    public $timeout = 10;

    /** 将一次节点上报加入流量扣量队列。 */
    public function __construct(array $data, array $server, $protocol, ?string $batchId = null, ?int $sequence = null)
    {
        $this->onQueue('traffic_fetch');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->batchId = $batchId;
        $this->sequence = $sequence;
    }

    /** 按上报时的倍率分别计算上下行扣量，每个方向只计整字节。 */
    public function handle(): void
    {
        if (!$this->data) {
            return;
        }

        $batched = $this->batchId !== null || $this->sequence !== null || config('queue.traffic_batches', false);
        if ($batched && ($this->batchId === null || $this->sequence === null)) {
            throw new RuntimeException('Missing traffic batch identity.');
        }

        validator($this->server, [
            'rate' => 'required|numeric|decimal:0,2|between:0,99999999.99',
        ])->validate();
        $rate = BigDecimal::of((string) $this->server['rate']);
        $billableBytes = static fn ($bytes): int => $rate->multipliedBy($bytes)
            ->toScale(0, RoundingMode::Down)->toInt();

        // 整批换算成功后再写入，避免后续用户换算溢出时重试导致前面的用户重复扣量。
        $increments = [];
        foreach ($this->data as $userId => $bytes) {
            [$upload, $download] = $batched ? TrafficBatch::directions($userId, $bytes) : $bytes;
            $increments[$userId] = [$billableBytes($upload), $billableBytes($download)];
        }

        if ($batched) {
            TrafficBatch::publish($this->batchId, $this->sequence, $increments);
            return;
        }

        foreach ($increments as $userId => [$upload, $download]) {
            Redis::hincrby('v2board_upload_traffic', $userId, $upload);
            Redis::hincrby('v2board_download_traffic', $userId, $download);
        }
    }
}
