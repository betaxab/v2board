<?php

namespace App\Utils;

class CacheKey
{
    // 流量队列和落库任务共用的 Redis 原始键，保留已有前缀和历史数据。
    public const TRAFFIC_SEQUENCE = 'v2board_traffic_sequence';
    public const TRAFFIC_PENDING = 'v2board_traffic_pending';
    public const TRAFFIC_CURSOR = 'v2board_traffic_cursor';
    public const TRAFFIC_ACTIVE = 'v2board_traffic_posting';
    public const TRAFFIC_ATTEMPTS = 'v2board_traffic_attempts';
    public const TRAFFIC_DONE_PREFIX = 'v2board_traffic_done_';
    public const TRAFFIC_LEGACY_UPLOAD = 'v2board_upload_traffic';
    public const TRAFFIC_LEGACY_DOWNLOAD = 'v2board_download_traffic';

    CONST KEYS = [
        'EMAIL_VERIFY_CODE' => '邮箱验证码',
        'LAST_SEND_EMAIL_VERIFY_TIMESTAMP' => '最后一次发送邮箱验证码时间',
        'SERVER_VMESS_ONLINE_USER' => '节点在线用户',
        'SERVER_VMESS_LAST_CHECK_AT' => '节点最后检查时间',
        'SERVER_VMESS_LAST_PUSH_AT' => '节点最后推送时间',
        'SERVER_TROJAN_ONLINE_USER' => 'trojan节点在线用户',
        'SERVER_TROJAN_LAST_CHECK_AT' => 'trojan节点最后检查时间',
        'SERVER_TROJAN_LAST_PUSH_AT' => 'trojan节点最后推送时间',
        'SERVER_SHADOWSOCKS_ONLINE_USER' => 'ss节点在线用户',
        'SERVER_SHADOWSOCKS_LAST_CHECK_AT' => 'ss节点最后检查时间',
        'SERVER_SHADOWSOCKS_LAST_PUSH_AT' => 'ss节点最后推送时间',
        'SERVER_HYSTERIA_ONLINE_USER' => 'hysteria节点在线用户',
        'SERVER_HYSTERIA_LAST_CHECK_AT' => 'hysteria节点最后检查时间',
        'SERVER_HYSTERIA_LAST_PUSH_AT' => 'hysteria节点最后推送时间',
        'SERVER_TUIC_ONLINE_USER' => 'tuic节点在线用户',
        'SERVER_TUIC_LAST_CHECK_AT' => 'tuic节点最后检查时间',
        'SERVER_TUIC_LAST_PUSH_AT' => 'tuic节点最后推送时间',
        'SERVER_VLESS_ONLINE_USER' => 'vless节点在线用户',
        'SERVER_VLESS_LAST_CHECK_AT' => 'vless节点最后检查时间',
        'SERVER_VLESS_LAST_PUSH_AT' => 'vless节点最后推送时间',
        'SERVER_ANYTLS_ONLINE_USER' => 'anytls节点在线用户',
        'SERVER_ANYTLS_LAST_CHECK_AT' => 'anytls节点最后检查时间',
        'SERVER_ANYTLS_LAST_PUSH_AT' => 'anytls节点最后推送时间',
        'SERVER_V2NODE_ONLINE_USER' => 'v2node节点在线用户',
        'SERVER_V2NODE_LAST_CHECK_AT' => 'v2node节点最后检查时间',
        'SERVER_V2NODE_LAST_PUSH_AT' => 'v2node节点最后推送时间',
        'TEMP_TOKEN' => '临时令牌',
        'LAST_SEND_EMAIL_REMIND_TRAFFIC' => '最后发送流量邮件提醒',
        'SCHEDULE_LAST_CHECK_AT' => '计划任务最后检查时间',
        'REGISTER_IP_RATE_LIMIT' => '注册频率限制',
        'LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP' => '最后一次发送登入链接时间',
        'PASSWORD_ERROR_LIMIT' => '密码错误次数限制',
        'USER_SESSIONS' => '用户session',
        'FORGET_REQUEST_LIMIT' => '找回密码次数限制',
        'IP_RISK_BLACKLIST_SNAPSHOT' => 'IP风险黑名单快照',
        'IP_RISK_BLACKLIST_SOURCE' => 'IP风险黑名单单源快照',
        'IP_RISK_BLACKLIST_SOURCES' => 'IP风险黑名单来源索引',
        'IP_RISK_BLACKLIST_REFRESH_STATUS' => 'IP风险黑名单刷新状态',
        'IP_RISK_BLACKLIST_REFRESH_LOCK' => 'IP风险黑名单刷新锁',
        'IP_RISK_BLACKLIST_REFRESH_DISABLED' => 'IP风险黑名单刷新关闭标记',
        'EMAIL_RISK_BLACKLIST_SNAPSHOT' => '邮件风险黑名单快照',
        'EMAIL_RISK_BLACKLIST_SOURCE' => '邮件风险黑名单单源快照',
        'EMAIL_RISK_BLACKLIST_SOURCES' => '邮件风险黑名单来源索引',
        'EMAIL_RISK_BLACKLIST_REFRESH_STATUS' => '邮件风险黑名单刷新状态',
        'EMAIL_RISK_BLACKLIST_REFRESH_LOCK' => '邮件风险黑名单刷新锁',
        'EMAIL_RISK_BLACKLIST_REFRESH_DISABLED' => '邮件风险黑名单刷新关闭标记'
    ];

    public static function get(string $key, $uniqueValue)
    {
        if (!in_array($key, array_keys(self::KEYS))) {
            abort(500, 'key is not in cache key list');
        }
        return $key . '_' . $uniqueValue;
    }
}
