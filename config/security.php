<?php

declare(strict_types=1);

return [
    'max_input_length' => (int) env('SECURITY_MAX_INPUT_LENGTH', 12000),
    'allowed_html_tags' => [
        'strong',
        'em',
        'b',
        'i',
        'u',
        'p',
        'br',
        'ul',
        'ol',
        'li',
        'code',
        'pre',
        'blockquote',
    ],
    'forbidden_html_tags' => [
        'script',
        'iframe',
        'embed',
        'object',
        'svg',
        'math',
    ],
    'forbidden_attributes' => [
        'on*',
        'style',
        'formaction',
        'xlink:href',
    ],

    'lockdown' => (bool) env('SECURITY_LOCKDOWN', false),

    'admin_two_factor' => [
        'required' => (bool) env('ADMIN_TWO_FACTOR_REQUIRED', true),
        'setup_authorization_ttl_seconds' => 600,
    ],

    'role_permissions' => [
        'newbie' => ['torrent.browse', 'torrent.download', 'tracker.access', 'rss.access', 'watch.access', 'account.access', 'profile.view', 'api.access', 'invites.own'],
        'user' => ['forum.access', 'forum.post', 'comment.post', 'torrent.browse', 'torrent.download', 'tracker.access', 'rss.access', 'watch.access', 'account.access', 'profile.view', 'messages.access', 'api.access', 'invites.own'],
        'power_user' => ['forum.access', 'forum.post', 'comment.post', 'torrent.browse', 'torrent.download', 'tracker.access', 'rss.access', 'watch.access', 'account.access', 'profile.view', 'messages.access', 'api.access', 'invites.own'],
        'uploader' => ['forum.access', 'forum.post', 'comment.post', 'torrent.browse', 'torrent.download', 'tracker.access', 'torrent.upload', 'torrent.own', 'rss.access', 'watch.access', 'account.access', 'profile.view', 'messages.access', 'api.access', 'invites.own', 'hnr.exempt'],
        'moderator' => ['forum.access', 'forum.post', 'forum.lock_pin', 'forum.moderate', 'comment.post', 'comment.delete', 'torrent.browse', 'torrent.download', 'tracker.access', 'torrent.upload', 'torrent.own', 'rss.access', 'watch.access', 'account.access', 'profile.view', 'messages.access', 'api.access', 'invites.own', 'invites.create', 'invites.manage', 'moderation.view', 'moderation.approve', 'moderation.reject', 'torrent.edit', 'torrent.delete', 'torrent.hidden', 'torrent.banned_announce', 'feedback.manage', 'ratio.exempt', 'hnr.exempt'],
        'admin' => ['forum.access', 'forum.post', 'forum.create', 'forum.lock_pin', 'forum.moderate', 'forum.delete_topic', 'comment.post', 'comment.delete', 'torrent.browse', 'torrent.download', 'tracker.access', 'torrent.upload', 'torrent.own', 'rss.access', 'watch.access', 'account.access', 'profile.view', 'messages.access', 'api.access', 'users.manage', 'users.assign_role', 'invites.own', 'invites.create', 'invites.manage', 'invites.revoke_any', 'moderation.view', 'moderation.approve', 'moderation.reject', 'torrent.edit', 'torrent.delete', 'torrent.hidden', 'torrent.banned_announce', 'feedback.manage', 'admin.access', 'admin.logs', 'admin.metadata', 'admin.ratio', 'system.lockdown', 'ratio.exempt', 'hnr.exempt'],
        'sysop' => ['forum.access', 'forum.post', 'forum.create', 'forum.lock_pin', 'forum.moderate', 'forum.delete_topic', 'comment.post', 'comment.delete', 'torrent.browse', 'torrent.download', 'tracker.access', 'torrent.upload', 'torrent.own', 'rss.access', 'watch.access', 'account.access', 'profile.view', 'messages.access', 'api.access', 'users.manage', 'users.rename_admin', 'users.assign_role', 'users.access', 'invites.own', 'invites.create', 'invites.manage', 'invites.revoke_any', 'moderation.view', 'moderation.approve', 'moderation.reject', 'torrent.edit', 'torrent.delete', 'torrent.block', 'torrent.hidden', 'torrent.banned_announce', 'feedback.manage', 'admin.access', 'admin.logs', 'admin.catalog', 'admin.metadata', 'admin.ratio', 'admin.credits', 'admin.hnr', 'admin.registration', 'system.settings', 'system.operations', 'system.lockdown', 'ratio.exempt', 'hnr.exempt', 'permissions.manage'],
    ],

    'rate_limits' => [
        'login' => env('SECURITY_RATE_LIMIT_LOGIN', '5,1'),
        'login_account' => env('SECURITY_RATE_LIMIT_LOGIN_ACCOUNT', '20,60'),
        'login_ip' => env('SECURITY_RATE_LIMIT_LOGIN_IP', '100,60'),
        'admin_two_factor' => env('SECURITY_RATE_LIMIT_ADMIN_TWO_FACTOR', '5,1'),
        'admin_two_factor_account' => env('SECURITY_RATE_LIMIT_ADMIN_TWO_FACTOR_ACCOUNT', '20,60'),
        'admin_two_factor_ip' => env('SECURITY_RATE_LIMIT_ADMIN_TWO_FACTOR_IP', '100,60'),
        'register' => '3,60',
        'password_reset' => '3,60',
        'torrent_upload' => '10,60',
        'api' => '60,1',
        'admin' => '30,1',
        'search' => '30,1',
        'torrent_browse' => '60,1',
        'torrent_browse_web' => env('SECURITY_RATE_LIMIT_TORRENT_BROWSE_WEB', '180,1'),
        'torrent_details' => '90,1',
        'torrent_download' => '45,1',
        'moderation' => '60,1',
        'torrent_moderation' => env('SECURITY_RATE_LIMIT_TORRENT_MODERATION', env('SECURITY_RATE_LIMIT_MODERATION', '60,1')),
    ],

    'production_hardening_enabled' => (bool) env('NEXTGN_PRODUCTION_HARDENING', false),

    'api' => [
        'allowed_time_skew_seconds' => (int) env('API_ALLOWED_TIME_SKEW', 120),
        'default_rate_limit' => env('API_DEFAULT_RATE_LIMIT', env('SECURITY_RATE_LIMIT_API', '60,1')),
    ],
];
