<?php

namespace App\Jobs;

use App\Models\StatUser;
use App\Services\ServerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $data;
    protected $server;
    protected $protocol;
    protected $recordType;
    protected ?int $recordAt = null;

    public $tries = 3;
    public $timeout = 60;

    /** 将一次节点上报加入用户统计队列。 */
    public function __construct(array $data, array $server, $protocol, $recordType = 'd', ?int $recordAt = null)
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
        $this->recordAt = $recordAt;
    }

    /** 按用户、日期、上报节点和倍率原子累加流量，所有批次一起提交或回滚。 */
    public function handle(): void
    {
        if (!$this->data) {
            return;
        }

        ServerService::assertTrafficNode($this->server, $this->protocol);
        $attributes = [
            'server_id' => $this->server['id'],
            'server_type' => $this->protocol,
            'server_rate' => $this->server['rate'],
            'record_type' => $this->recordType,
            'record_at' => $this->recordAt ?? today()->timestamp,
        ];

        $increments = [
            'u' => DB::raw('u + VALUES(u)'),
            'd' => DB::raw('d + VALUES(d)'),
        ];

        // 各节点按相同的用户顺序加锁，减少并发写入时的死锁。
        ksort($this->data, SORT_NUMERIC);
        DB::transaction(function () use ($attributes, $increments) {
            foreach (array_chunk($this->data, 500, true) as $chunk) {
                $rows = [];
                foreach ($chunk as $userId => [$upload, $download]) {
                    $rows[] = $attributes + ['user_id' => $userId, 'u' => $upload, 'd' => $download];
                }
                StatUser::upsert($rows, ['user_id', 'record_at', 'server_type', 'server_id', 'server_rate'], $increments);
            }
        }, 3);
    }
}
