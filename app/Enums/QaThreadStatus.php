<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 質問掲示板スレッド (QaThread) の解決状態を表す Enum。
 *
 * - [*] → Open: 受講生による質問投稿
 * - Open → Resolved: 投稿者本人による「解決済にする」(resolved_at を記録)
 * - Resolved → Open: 投稿者本人による「未解決に戻す」(resolved_at をクリア)
 *
 * 「未回答 / 対応中」は Open のうち回答件数 0 / 1 以上で画面側が出し分ける表示上の区分で、状態としては持たない。
 */
enum QaThreadStatus: string
{
    case Open = 'open';
    case Resolved = 'resolved';

    public function label(): string
    {
        return match ($this) {
            self::Open => '未解決',
            self::Resolved => '解決済',
        };
    }

    /**
     * 一覧の絞り込み値(`status=unresolved|resolved`)から Enum を引く。未指定 / 不正値は null(= すべて)。
     */
    public static function fromFilter(?string $filter): ?self
    {
        return match ($filter) {
            'unresolved' => self::Open,
            'resolved' => self::Resolved,
            default => null,
        };
    }
}
