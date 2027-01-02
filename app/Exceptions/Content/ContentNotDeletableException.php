<?php

declare(strict_types=1);

namespace App\Exceptions\Content;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 削除できない教材階層・Section 紐づき問題に対して削除操作が試行された場合に throw される(HTTP 409)。
 *
 * - 公開中(Published)
 * - 配下の教材・画像が残っている(外部キーが restrictOnDelete のため、先に配下を削除してもらう)
 * - 受講生の学習記録(学習時間 / 読了 / 解答)がある
 *
 * 利用先: Part / Chapter / Section / SectionQuestion の DestroyAction。
 * Entity ごとの static ファクトリ(forPart / forChapter / forSection / forSectionQuestion)経由で呼出側からはメッセージ文字列を渡さない。
 */
final class ContentNotDeletableException extends ConflictHttpException
{
    public static function forPart(): self
    {
        return self::build('Part');
    }

    public static function forChapter(): self
    {
        return self::build('Chapter');
    }

    public static function forSection(): self
    {
        return self::build('Section');
    }

    public static function forSectionQuestion(): self
    {
        return self::build('演習問題');
    }

    public static function partHasChapters(): self
    {
        return self::buildForChildren('Part', 'Chapter');
    }

    public static function chapterHasSections(): self
    {
        return self::buildForChildren('Chapter', 'Section');
    }

    public static function sectionHasImages(): self
    {
        return self::buildForChildren('Section', '画像');
    }

    public static function sectionHasLearningRecords(): self
    {
        return self::buildForLearningRecords('Section');
    }

    public static function sectionQuestionHasLearningRecords(): self
    {
        return self::buildForLearningRecords('演習問題');
    }

    private static function buildForChildren(string $entityLabel, string $childLabel): self
    {
        return new self(sprintf(
            '%2$sが残っている%1$sは削除できません。先に%2$sを削除してください。',
            $entityLabel,
            $childLabel,
        ));
    }

    private static function buildForLearningRecords(string $entityLabel): self
    {
        return new self(sprintf('受講生の学習記録がある%sは削除できません。', $entityLabel));
    }

    private static function build(string $entityLabel): self
    {
        return new self(sprintf(
            '公開中の%sは削除できません。先に下書きに戻してから削除してください。',
            $entityLabel,
        ));
    }

    private function __construct(string $message)
    {
        parent::__construct($message);
    }
}
