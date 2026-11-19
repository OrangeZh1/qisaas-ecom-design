<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\common\logic\BaseLogic;
use app\ecom_design\service\AnalysisWatermarkService;
use RuntimeException;
use think\facade\Db;

class AnalysisWatermarkLogic extends BaseLogic
{
    public static function detail(): array
    {
        return AnalysisWatermarkService::detail(self::tenantId());
    }

    public static function save(array $params): bool
    {
        try {
            $tenantId = self::tenantId();
            $lockName = 'ed_analysis_watermark_' . substr(hash('sha256', (string)$tenantId), 0, 38);
            $rows = Db::query('SELECT GET_LOCK(?, 3) AS `acquired`', [$lockName]);
            if (intval($rows[0]['acquired'] ?? 0) !== 1) {
                throw new RuntimeException('水印配置正在保存，请稍后再试');
            }
            try {
                AnalysisWatermarkService::save($params, $tenantId);
            } finally {
                try {
                    Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
                } catch (\Throwable) {
                    // 数据库连接释放时会自动释放命名锁。
                }
            }
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function tenantId(): int
    {
        $tenantId = intval(request()->tenantId ?? request()->tenant_id ?? 0);
        if ($tenantId <= 0) {
            throw new RuntimeException('水印配置缺少有效租户');
        }
        return $tenantId;
    }
}
