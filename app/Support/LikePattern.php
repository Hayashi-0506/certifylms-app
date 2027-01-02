<?php

declare(strict_types=1);

namespace App\Support;

/**
 * キーワードの部分一致検索で使う LIKE のパターンを組み立てる。
 *
 * 利用者が入力した `%` と `_` を、ワイルドカードではなく文字どおりに扱う。
 * エスケープ文字は MySQL / SQLite の両方で同じ意味になる `!` とし、クエリ側で `LIKE ? ESCAPE '!'` と組み合わせて使う。
 */
final class LikePattern
{
    public static function contains(string $keyword): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword).'%';
    }
}
