<?php
namespace app\api\controller\app\ecom_design;

use app\common\enum\FileEnum;
use app\common\service\FileService;
use app\common\service\StorageConfigService;
use app\common\service\storage\Driver as StorageDriver;
use app\ecom_design\service\SourceAssetGuard;
use app\ecom_design\service\FfmpegCoverService;
use app\ecom_design\service\GenerationResultAssetService;
use think\facade\Db;

/** AI 电商设计素材上传；不复用只校验扩展名的框架通用上传入口。 */
class SourceController extends BaseEcomDesignController
{
    private const MAX_SOURCE_BYTES = 10 * 1024 * 1024;
    private const MAX_VIDEO_SOURCE_BYTES = 100 * 1024 * 1024;
    private const MAX_IMAGE_DIMENSION = 8192;
    private const MAX_IMAGE_PIXELS = 16_000_000;

    public function uploadImage()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        try {
            $file = $this->request->file('file');
            if (!$file) {
                throw new \RuntimeException('请选择分析素材图片');
            }
            $size = intval($file->getSize());
            if ($size <= 0 || $size > self::MAX_SOURCE_BYTES) {
                throw new \RuntimeException('分析素材图片不能超过10MB');
            }
            $path = (string)$file->getPathname();
            $info = $path !== '' ? @getimagesize($path) : false;
            $mime = strtolower((string)($info['mime'] ?? ''));
            $extensions = [
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/png' => ['png'],
                'image/webp' => ['webp'],
                'image/gif' => ['gif'],
            ];
            $extension = strtolower((string)$file->extension());
            if (!$info || !isset($extensions[$mime]) || !in_array($extension, $extensions[$mime], true)) {
                throw new \RuntimeException('分析素材只支持真实的JPG、PNG、WebP或GIF图片，文件类型与扩展名必须一致');
            }
            $width = intval($info[0] ?? 0);
            $height = intval($info[1] ?? 0);
            if ($width < 1
                || $height < 1
                || $width > self::MAX_IMAGE_DIMENSION
                || $height > self::MAX_IMAGE_DIMENSION
                || $width > intdiv(self::MAX_IMAGE_PIXELS, $height)) {
                throw new \RuntimeException('分析素材图片尺寸超过安全上限');
            }

            $tenantId = intval($this->request->tenantId ?? $this->request->tenant_id ?? 0);
            $uploadGuard = SourceAssetGuard::acquireDirectUploadGuard($tenantId, intval($this->userId), $size);
            $driver = null;
            $uploadedUri = '';
            try {
                $driver = new StorageDriver(StorageConfigService::getUploadConfig());
                // 内部上传模式确保本地存储直接进入 public；文件名不采信客户端输入。
                $driver->setUploadFileByReal($path, bin2hex(random_bytes(16)) . '.' . $extension);
                $saveDir = StorageConfigService::formatTenantUploadDir('uploads/ecom_design/sources') . '/' . date('Ymd');
                if (!$driver->upload($saveDir)) {
                    throw new \RuntimeException($driver->getError() ?: '分析素材上传失败');
                }
                $fileName = str_replace('\\', '/', (string)$driver->getFileName());
                if ($fileName === '') throw new \RuntimeException('分析素材存储文件名无效');
                $uploadedUri = trim($saveDir, '/') . '/' . ltrim($fileName, '/');
                $originalName = trim((string)preg_replace(
                    '/[\x00-\x1F\x7F]+/',
                    '',
                    basename(str_replace('\\', '/', (string)$file->getOriginalName()))
                ));
                if ($originalName === '') $originalName = basename($uploadedUri);
                try {
                    $fileId = Db::name('tenant_file')->insertGetId([
                        'tenant_id' => $tenantId,
                        'cid' => 0,
                        'source_id' => intval($this->userId),
                        'source' => FileEnum::SOURCE_USER,
                        'type' => FileEnum::IMAGE_TYPE,
                        'name' => mb_substr($originalName, 0, 128),
                        'uri' => $uploadedUri,
                        'create_time' => time(),
                        'update_time' => time(),
                        'delete_time' => null,
                    ]);
                    if (intval($fileId) <= 0) throw new \RuntimeException('分析素材记录保存失败');
                } catch (\Throwable $e) {
                    $driver->delete($uploadedUri);
                    throw $e;
                }
                $result = [
                    'id' => intval($fileId),
                    'cid' => 0,
                    'type' => FileEnum::IMAGE_TYPE,
                    'name' => mb_substr($originalName, 0, 128),
                    'uri' => FileService::getFileUrl($uploadedUri),
                    'url' => $uploadedUri,
                ];
            } finally {
                SourceAssetGuard::releaseDirectUploadGuard($uploadGuard);
            }
            return $this->success('上传成功', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /** 参考视频专用上传：扩展名、真实 MIME 与 FFprobe 解码结果必须同时通过。 */
    public function uploadVideo()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        try {
            $file = $this->request->file('file');
            if (!$file) {
                throw new \RuntimeException('请选择参考视频');
            }
            $size = intval($file->getSize());
            if ($size <= 0 || $size > self::MAX_VIDEO_SOURCE_BYTES) {
                throw new \RuntimeException('参考视频不能超过100MB');
            }
            $path = (string)$file->getPathname();
            $extension = strtolower((string)$file->extension());
            $allowed = [
                'mp4' => ['video/mp4'],
                'mov' => ['video/quicktime'],
                'webm' => ['video/webm'],
            ];
            $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
            $mime = $finfo && $path !== '' ? strtolower(trim((string)finfo_file($finfo, $path))) : '';
            if ($finfo) finfo_close($finfo);
            if (!isset($allowed[$extension]) || $mime === '' || !in_array($mime, $allowed[$extension], true)) {
                throw new \RuntimeException('参考视频只支持真实的 MP4、MOV 或 WebM 文件，文件类型与扩展名必须一致');
            }
            $probe = FfmpegCoverService::inspect($path);
            SourceAssetGuard::assertReferenceVideoProbe($probe);

            $tenantId = intval($this->request->tenantId ?? $this->request->tenant_id ?? 0);
            $userId = intval($this->userId);
            $uploadGuard = SourceAssetGuard::acquireDirectVideoUploadGuard($tenantId, $userId, $size);
            $driver = null;
            $uploadedUri = '';
            $storageCommitted = false;
            try {
                $driver = new StorageDriver(StorageConfigService::getUploadConfig());
                $driver->setUploadFileByReal($path, bin2hex(random_bytes(16)) . '.' . $extension);
                $saveDir = StorageConfigService::formatTenantUploadDir('uploads/ecom_design/video-sources') . '/' . date('Ymd');
                if (!$driver->upload($saveDir)) {
                    throw new \RuntimeException($driver->getError() ?: '参考视频上传失败');
                }
                $storageCommitted = true;
                $fileName = str_replace('\\', '/', (string)$driver->getFileName());
                if ($fileName === '') throw new \RuntimeException('参考视频存储文件名无效');
                $uploadedUri = trim($saveDir, '/') . '/' . ltrim($fileName, '/');
                $originalName = trim((string)preg_replace(
                    '/[\x00-\x1F\x7F]+/',
                    '',
                    basename(str_replace('\\', '/', (string)$file->getOriginalName()))
                ));
                if ($originalName === '') $originalName = basename($uploadedUri);
                try {
                    $fileId = Db::name('tenant_file')->insertGetId([
                        'tenant_id' => $tenantId,
                        'cid' => 0,
                        'source_id' => $userId,
                        'source' => FileEnum::SOURCE_USER,
                        'type' => FileEnum::VIDEO_TYPE,
                        'name' => mb_substr($originalName, 0, 128),
                        'uri' => $uploadedUri,
                        'create_time' => time(),
                        'update_time' => time(),
                        'delete_time' => null,
                    ]);
                    if (intval($fileId) <= 0) throw new \RuntimeException('参考视频记录保存失败');
                } catch (\Throwable $e) {
                    if ($driver->delete($uploadedUri)) {
                        $uploadedUri = '';
                        $storageCommitted = false;
                    }
                    throw $e;
                }
                $result = [
                    'id' => intval($fileId),
                    'cid' => 0,
                    'type' => FileEnum::VIDEO_TYPE,
                    'name' => mb_substr($originalName, 0, 128),
                    'uri' => FileService::getFileUrl($uploadedUri),
                    'url' => $uploadedUri,
                    'mime_type' => $mime,
                    'bytes' => $size,
                    'duration' => round(floatval($probe['duration'] ?? 0), 3),
                    'width' => intval($probe['width'] ?? 0),
                    'height' => intval($probe['height'] ?? 0),
                ];
            } catch (\Throwable $e) {
                if (!$storageCommitted) {
                    SourceAssetGuard::rollbackDirectVideoUploadBudget($tenantId, $userId, $size);
                }
                throw $e;
            } finally {
                SourceAssetGuard::releaseDirectVideoUploadGuard($uploadGuard);
            }
            return $this->success('上传成功', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function reuseResult()
    {
        $deny = $this->checkApp();
        if ($deny) return $deny;
        try {
            $tenantId = intval($this->request->tenantId ?? $this->request->tenant_id ?? 0);
            $result = GenerationResultAssetService::copyOwnedImage(
                $tenantId,
                intval($this->userId),
                intval($this->request->post('result_id', 0))
            );
            return $this->success('作品已加入本次创作素材', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
