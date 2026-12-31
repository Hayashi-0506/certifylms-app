<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Notification;

use App\Http\Requests\Notification\IndexRequest as NotificationIndexRequest;

/**
 * 通知 JSON API の一覧の取得条件。通知一覧画面の条件(タブ・ページ)に、1 ページ件数を加える。
 */
class IndexRequest extends NotificationIndexRequest
{
    private const DEFAULT_PER_PAGE = 20;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'per_page' => '1ページ件数',
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
