<?php

declare(strict_types=1);

namespace App\Exceptions\GoogleCalendar;

use RuntimeException;

/**
 * Google カレンダーとの通信・認可に失敗したことを表す例外。
 *
 * GoogleCalendarClient の実装が Google 側のエラー(通信失敗 / トークン失効 / 認可コード不正 / ID トークン検証失敗 等)を
 * この例外に包んで投げる。面談機能の側(GoogleCalendarSyncService)は捕まえて report し、Google 連携なしの動作に戻す。
 */
class GoogleCalendarException extends RuntimeException {}
