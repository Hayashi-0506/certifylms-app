<?php

declare(strict_types=1);

/**
 * ダッシュボード関連の設定。管理者ダッシュボードの集計(全体 KPI / 資格別修了率)のキャッシュを管理する。
 * 保存先は既定のキャッシュストア(config/cache.php の default)を使う。
 */
return [
    /*
     * 集計キャッシュの保存時間(秒)。0 にするとキャッシュせず、表示のたびに集計する。
     * 受講状態が変わったときは保存時間を待たずに無効化されるため、
     * この値は資格名の変更など、即時に無効化しない変化が画面に反映されるまでの最大時間になる。
     */
    'admin_cache_ttl' => (int) env('DASHBOARD_ADMIN_CACHE_TTL', 300),

    'admin_kpi_cache_key' => 'dashboard:admin:kpi',
    'admin_completion_rate_cache_key' => 'dashboard:admin:completion-rate',
];
