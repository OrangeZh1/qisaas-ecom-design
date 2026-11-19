<?php
namespace app\ecom_design\command;

use app\ecom_design\service\AiExecutionService;
use app\ecom_design\service\ExportPackageService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\console\input\Option;
use think\facade\Db;

class AiWorker extends Command
{
    protected function configure()
    {
        $this->setName('ecom_design:ai-worker')->setDescription('AI电商设计真实AI任务Worker')
            ->addOption('once', null, Option::VALUE_NONE, '仅执行一轮（定时任务兜底模式）')
            ->addOption('daemon', null, Option::VALUE_NONE, '持续运行')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单轮任务数', 20)
            ->addOption('sleep', null, Option::VALUE_OPTIONAL, '守护模式休眠秒数', 2);
    }

    protected function execute(Input $input, Output $output)
    {
        $once = boolval($input->getOption('once'));
        $daemon = !$once && boolval($input->getOption('daemon'));
        $limit = max(1, intval($input->getOption('limit')));
        $sleep = max(1, intval($input->getOption('sleep')));
        $lastHeartbeat = 0;
        do {
            if ($lastHeartbeat === 0 || time() - $lastHeartbeat >= 30) {
                $lastHeartbeat = self::heartbeat();
            }
            $result = AiExecutionService::runOnce($limit);
            // 导出打包与 AI 执行共用已注册的应用 Worker 外壳，
            // 但使用独立表和独立锁；每轮最多处理 1 个 ZIP，避免长时间挤占 AI 轮询。
            $result['exports'] = ExportPackageService::runOnce();
            if ($lastHeartbeat === 0 || time() - $lastHeartbeat >= 30) {
                $lastHeartbeat = self::heartbeat();
            }
            $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE));
            if (!$daemon) break;
            sleep($sleep);
        } while (true);
        return 0;
    }

    private static function heartbeat(): int
    {
        $now = time();
        try {
            Db::name('dev_crontab')->where('command', 'ecom_design:ai-worker')->whereNull('delete_time')->update([
                'last_time' => $now,
                'error' => '',
                'update_time' => $now,
            ]);
        } catch (\Throwable) {
            // Worker 可独立运行；心跳表尚未安装时不阻断任务消费。
        }
        return $now;
    }
}
