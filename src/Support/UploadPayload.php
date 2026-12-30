<?php

namespace Tomorrowxxy\DcatAdminVditor\Support;

use RuntimeException;

/**
 * 上传上下文 HMAC 签名与验签工具，防止客户端篡改 disk / dir / max_size / extensions 等敏感参数。
 */
class UploadPayload
{
    /**
     * 默认签名有效期（秒）：12 小时。
     */
    const DEFAULT_TTL = 43200;

    /**
     * 生成带 HMAC-SHA256 签名的上传载荷令牌。
     *
     * @param  array  $payload
     * @param  string  $secret
     * @param  int  $ttl
     * @param  int|null  $now
     * @return string
     */
    public static function sign(array $payload, string $secret, int $ttl = self::DEFAULT_TTL, ?int $now = null): string
    {
        if ($secret === '') {
            throw new RuntimeException('Upload payload secret key must not be empty.');
        }

        $now = $now ?? time();
        $payload['exp'] = $now + max(60, $ttl);

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Failed to encode upload payload.');
        }

        $encodedPayload = self::base64UrlEncode($json);
        $signature = self::base64UrlEncode(hash_hmac('sha256', $encodedPayload, $secret, true));

        return $encodedPayload.'.'.$signature;
    }

    /**
     * 验证并解析上传载荷令牌。
     *
     * @param  string  $token
     * @param  string  $secret
     * @param  int|null  $now
     * @return array|null
     */
    public static function verify(string $token, string $secret, ?int $now = null): ?array
    {
        if ($token === '' || $secret === '') {
            return null;
        }

        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }

        [$encodedPayload, $encodedSignature] = $parts;
        if ($encodedPayload === '' || $encodedSignature === '') {
            return null;
        }

        $expectedSignature = self::base64UrlEncode(hash_hmac('sha256', $encodedPayload, $secret, true));
        if (! hash_equals($expectedSignature, $encodedSignature)) {
            return null;
        }

        $json = self::base64UrlDecode($encodedPayload);
        if ($json === false) {
            return null;
        }

        $payload = json_decode($json, true);
        if (! is_array($payload)) {
            return null;
        }

        $now = $now ?? time();
        if (! isset($payload['exp']) || ! is_int($payload['exp']) || $payload['exp'] < $now) {
            return null;
        }

        return $payload;
    }

    /**
     * 解析应用签名密钥（兼容 Laravel 的 base64: 前缀）。
     *
     * @param  string|null  $appKey
     * @return string
     */
    public static function resolveSecret(?string $appKey = null): string
    {
        if ($appKey === null && function_exists('config')) {
            $appKey = (string) config('app.key', '');
        }

        $appKey = (string) $appKey;
        if (strpos($appKey, 'base64:') === 0) {
            $decoded = base64_decode(substr($appKey, 7), true);
            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }

        if ($appKey === '') {
            throw new RuntimeException('Laravel app.key is not configured; cannot sign Vditor upload payload.');
        }

        return $appKey;
    }

    /**
     * URL 安全 Base64 编码。
     *
     * @param  string  $data
     * @return string
     */
    protected static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * URL 安全 Base64 解码。
     *
     * @param  string  $data
     * @return string|false
     */
    protected static function base64UrlDecode(string $data)
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}
