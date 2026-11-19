<?php
namespace app\ecom_design\service;

class FfmpegCoverService
{
    private const MAX_VIDEO_DIMENSION = 8192;
    private const MAX_VIDEO_PIXELS = 33_177_600;
    private const MAX_VIDEO_DURATION = 3600.0;

    public static function ready(): bool
    {
        $env = AiInterfaceResourceService::environment();
        return !empty($env['ffmpeg_ready']) && !empty($env['ffprobe_ready']);
    }

    public static function readinessError(): string
    {
        $env = AiInterfaceResourceService::environment();
        $missing = [];
        if (trim((string)($env['ffmpeg_path'] ?? '')) === '') $missing[] = 'FFmpeg';
        if (trim((string)($env['ffprobe_path'] ?? '')) === '') $missing[] = 'FFprobe';
        if ($missing) {
            return '服务器未找到可执行的 ' . implode(' / ', $missing)
                . '；请确认 PHP-FPM 用户的 PATH，或配置 ECOM_DESIGN_FFMPEG_BIN / ECOM_DESIGN_FFPROBE_BIN 绝对路径';
        }
        if (empty($env['process_ready'])) {
            return '服务器已找到 FFmpeg/FFprobe，但 PHP proc_open/proc_get_status/proc_close 被禁用';
        }
        return '';
    }

    /**
     * Verify that an untrusted supplier payload is a decodable video before it
     * is uploaded to tenant storage. HTTP Content-Type alone is not evidence.
     */
    public static function inspect(string $videoPath): array
    {
        $env = AiInterfaceResourceService::environment();
        $ffprobe = (string)($env['ffprobe_path'] ?? '');
        if (empty($env['ffprobe_ready']) || $ffprobe === '') {
            return ['success' => false, 'message' => self::readinessError() ?: '服务器未配置可执行的 FFprobe'];
        }
        if (!is_file($videoPath) || filesize($videoPath) < 1024) {
            return ['success' => false, 'message' => '视频临时文件不存在或无效'];
        }

        $info = self::probe($ffprobe, $videoPath);
        $duration = floatval($info['duration'] ?? 0);
        $width = intval($info['width'] ?? 0);
        $height = intval($info['height'] ?? 0);
        if ($duration <= 0 || $duration > self::MAX_VIDEO_DURATION
            || $width <= 0 || $height <= 0
            || $width > self::MAX_VIDEO_DIMENSION || $height > self::MAX_VIDEO_DIMENSION
            || $width > intdiv(self::MAX_VIDEO_PIXELS, $height)) {
            return ['success' => false, 'message' => '供应商结果不是受支持的视频，或视频尺寸/时长超过安全上限'];
        }
        return [
            'success' => true,
            'message' => '',
            'duration' => $duration,
            'width' => $width,
            'height' => $height,
        ];
    }

    public static function make(string $videoPath, string $outputPath): array
    {
        $env = AiInterfaceResourceService::environment();
        if (empty($env['ffmpeg_ready'])) {
            return ['success' => false, 'message' => self::readinessError() ?: '服务器未配置可执行的 FFmpeg'];
        }
        if (!is_file($videoPath) || filesize($videoPath) < 1024) {
            return ['success' => false, 'message' => '视频临时文件不存在或无效'];
        }
        $info = self::inspect($videoPath);
        if (empty($info['success'])) {
            return ['success' => false, 'message' => (string)($info['message'] ?? '视频内容校验失败')];
        }
        $duration = floatval($info['duration'] ?? 0);
        $seek = $duration > 0 ? max(1.0, min(5.0, $duration * 0.25)) : 1.2;
        $dir = dirname($outputPath);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return ['success' => false, 'message' => '无法创建封面临时目录'];
        }
        $command = [
            (string)$env['ffmpeg_path'], '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-ss', number_format($seek, 3, '.', ''), '-i', $videoPath,
            '-frames:v', '1', '-vf', "scale=w='min(1280,iw)':h='min(1280,ih)':force_original_aspect_ratio=decrease",
            '-q:v', '3', $outputPath,
        ];
        $result = self::run($command, 30);
        if ($result['code'] !== 0 || !is_file($outputPath) || filesize($outputPath) < 1024) {
            @unlink($outputPath);
            return ['success' => false, 'message' => trim($result['stderr']) ?: 'FFmpeg 未生成有效封面'];
        }
        return ['success' => true, 'message' => '', 'seek' => $seek, 'duration' => $duration, 'width' => intval($info['width'] ?? 0), 'height' => intval($info['height'] ?? 0)];
    }

    private static function probe(string $ffprobe, string $videoPath): array
    {
        if ($ffprobe === '') return ['duration' => 0.0, 'width' => 0, 'height' => 0];
        $result = self::run([$ffprobe, '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'format=duration:stream=width,height', '-of', 'json', $videoPath], 15);
        $data = $result['code'] === 0 ? json_decode($result['stdout'], true) : [];
        return [
            'duration' => max(0.0, floatval($data['format']['duration'] ?? 0)),
            'width' => max(0, intval($data['streams'][0]['width'] ?? 0)),
            'height' => max(0, intval($data['streams'][0]['height'] ?? 0)),
        ];
    }

    private static function run(array $command, int $timeout): array
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) return ['code' => -1, 'stdout' => '', 'stderr' => '无法启动 FFmpeg 进程'];
        foreach ($pipes as $pipe) stream_set_blocking($pipe, false);
        $stdout = $stderr = '';
        $exitCode = -1;
        $started = microtime(true);
        do {
            $status = proc_get_status($process);
            $stdout .= stream_get_contents($pipes[1]);
            $stderr .= stream_get_contents($pipes[2]);
            if (!$status['running']) { $exitCode = intval($status['exitcode'] ?? -1); break; }
            if (microtime(true) - $started > $timeout) {
                proc_terminate($process, 9);
                $stderr .= '\n处理超时';
                break;
            }
            usleep(100000);
        } while (true);
        foreach ($pipes as $pipe) fclose($pipe);
        $closedCode = proc_close($process);
        $code = $closedCode >= 0 ? $closedCode : $exitCode;
        return ['code' => $code, 'stdout' => $stdout, 'stderr' => substr($stderr, -4096)];
    }
}
