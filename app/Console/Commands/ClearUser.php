<?php

namespace App\Console\Commands;

use App\Utils\TrafficPosting;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Illuminate\Console\Command;

class ClearUser extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'clear:user';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '清理用户';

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
        $builder = User::where('plan_id', NULL)
            ->where('transfer_enable', 0)
            ->where('expired_at', 0)
            ->where('last_login_at', NULL);
        $count = 0;
        $builder->chunkById(200, function ($users) use ($builder, &$count) {
            $count += DB::transaction(function () use ($users, $builder) {
                $locked = (clone $builder)->whereIn('id', $users->modelKeys())
                    ->orderBy('id')->lockForUpdate()->get();
                foreach ($locked as $user) {
                    TrafficPosting::guard($user);
                }
                return User::whereIn('id', $locked->modelKeys())->delete();
            });
        });
        $this->info("已删除{$count}位没有任何数据的用户");
    }
}
