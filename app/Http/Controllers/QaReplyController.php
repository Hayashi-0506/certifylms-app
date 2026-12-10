<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\QaReply\StoreRequest;
use App\Http\Requests\QaReply\UpdateRequest;
use App\Models\QaReply;
use App\Models\QaThread;
use App\UseCases\QaReply\DestroyAction;
use App\UseCases\QaReply\StoreAction;
use App\UseCases\QaReply\UpdateAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 質問掲示板の回答 Controller。投稿 / 編集は受講生・コーチ(`qa-board.replies.*`)、
 * 削除は回答者本人と管理者モデレーション(`admin.qa-board.replies.destroy`)で共用する。
 *
 * `{reply}` は scopeBindings で `{thread}` 配下の回答に限定して解決する(別スレッドの回答 ID は 404)。
 */
class QaReplyController extends Controller
{
    public function store(QaThread $thread, StoreRequest $request, StoreAction $action): RedirectResponse
    {
        $reply = $action($thread, $request->user(), $request->validated());

        return redirect()
            ->to(route('qa-board.show', $thread).'#reply-'.$reply->id)
            ->with('success', '回答を投稿しました。');
    }

    public function edit(QaThread $thread, QaReply $reply): View
    {
        $this->authorize('update', $reply);

        return view('qa-thread.reply-edit', [
            'thread' => $thread,
            'reply' => $reply,
        ]);
    }

    public function update(QaThread $thread, QaReply $reply, UpdateRequest $request, UpdateAction $action): RedirectResponse
    {
        $action($reply, $request->validated());

        return redirect()
            ->to(route('qa-board.show', $thread).'#reply-'.$reply->id)
            ->with('success', '回答を更新しました。');
    }

    public function destroy(QaThread $thread, QaReply $reply, Request $request, DestroyAction $action): RedirectResponse
    {
        $this->authorize('delete', $reply);

        $action($reply);

        return redirect()
            ->route($request->routeIs('admin.*') ? 'admin.qa-board.show' : 'qa-board.show', $thread)
            ->with('success', '回答を削除しました。');
    }
}
