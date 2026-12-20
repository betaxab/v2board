<?php

namespace App\Console\Commands;

use App\Models\Log;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Services\StatisticalService;
use Illuminate\Console\Command;

class ResetLog extends Command
{
    protected $builder;
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:log';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '清空日志';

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
        $retentionStart = StatisticalService::trafficRetentionStart();
        StatUser::where('record_at', '<', $retentionStart)->delete();
        StatServer::where('record_at', '<', $retentionStart)->delete();
        Log::where('created_at', '<', strtotime('-1 month', time()))->delete();
    }
}
