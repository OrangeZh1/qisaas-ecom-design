<?php
namespace app\api\controller\app\ecom_design;

use app\api\controller\BaseApiController;
use app\ecom_design\service\AiExecutionService;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class AiCallbackController extends BaseApiController
{
    public array $notNeedLogin = ['notify'];

    public function notify()
    {
        $contentType = strtolower((string)$this->request->header('content-type', ''));
        if (!str_contains($contentType, 'application/json') && !str_contains($contentType, 'application/x-www-form-urlencoded')) {
            return json(['code' => 0, 'msg' => 'unsupported content type'], 415);
        }
        $length = intval($this->request->header('content-length', 0));
        if ($length > 2 * 1024 * 1024) return json(['code' => 0, 'msg' => 'payload too large'], 413);
        $rateKey = 'ecom_ai_callback:' . hash('sha256', (string)$this->request->ip() . '|' . date('YmdHi'));
        try {
            if (!$this->consumeCallbackAttempt($rateKey, 60)) {
                return json(['code' => 0, 'msg' => 'too many requests'], 429);
            }
        } catch (\Throwable $e) {
            $this->logCallbackFailure('rate_limit', $e);
            return json(['code' => 0, 'msg' => 'callback temporarily unavailable'], 503);
        }
        $stream = fopen('php://input', 'rb');
        if ($stream === false) return json(['code' => 0, 'msg' => 'invalid payload'], 400);
        try {
            $raw = stream_get_contents($stream, 2 * 1024 * 1024 + 1);
        } finally {
            fclose($stream);
        }
        if ($raw === false) return json(['code' => 0, 'msg' => 'invalid payload'], 400);
        if (strlen($raw) > 2 * 1024 * 1024) return json(['code' => 0, 'msg' => 'payload too large'], 413);
        $payload = json_decode($raw, true);
        if (!is_array($payload)) $payload = $this->request->post();
        try {
            $result = AiExecutionService::receiveCallback(
                trim((string)$this->request->get('attempt', '')),
                trim((string)$this->request->get('token', '')),
                $raw,
                is_array($payload) ? $payload : [],
                $this->request->header(),
                $contentType
            );
            return json(['code' => 1, 'msg' => 'ok', 'data' => $result]);
        } catch (\Throwable $e) {
            $this->logCallbackFailure('rejected', $e);
            return json(['code' => 0, 'msg' => 'callback rejected'], 401);
        }
    }

    /**
     * Cache::inc 在部分文件缓存驱动下不是跨进程原子操作，使用数据库命名锁串行化同一窗口计数。
     */
    private function consumeCallbackAttempt(string $key, int $limit): bool
    {
        $lockName = 'ed_ai_callback_rate_' . substr(hash('sha256', $key), 0, 40);
        $rows = Db::query('SELECT GET_LOCK(?, 1) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) return false;
        try {
            if (!Cache::has($key)) Cache::set($key, 0, 90);
            $count = Cache::inc($key);
            if ($count === false) {
                $count = intval(Cache::get($key, 0)) + 1;
                Cache::set($key, $count, 90);
            }
            return intval($count) <= $limit;
        } finally {
            try {
                Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
            } catch (\Throwable) {
                // 当前连接关闭时 MySQL 会自动释放命名锁。
            }
        }
    }

    private function logCallbackFailure(string $stage, \Throwable $error): void
    {
        $attempt = trim((string)$this->request->get('attempt', ''));
        $message = preg_replace('/[\r\n]+/', ' ', $error->getMessage()) ?? 'unknown error';
        try {
            Log::warning(
                'ecom_design ai callback ' . $stage
                . ' attempt_hash=' . hash('sha256', $attempt)
                . ' error=' . mb_substr($message, 0, 512)
            );
        } catch (\Throwable) {
            // 记录失败不能改变对外的统一错误响应。
        }
    }
}
