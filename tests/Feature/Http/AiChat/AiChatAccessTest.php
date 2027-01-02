<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AiChatTestHelpers;
use Tests\TestCase;

/**
 * AI 相談のアクセス制御と機能スイッチを検証する。
 *
 * - 学習中の受講生だけが使える(コーチ・管理者・招待中 / 卒業 / 退会の受講生は 403、未ログインはログイン画面へ)
 * - 会話はオーナー本人だけが操作できる(他の受講生は 403)
 * - 機能スイッチ OFF: ルートが登録されず全ルート 404、ウィジェットとサイドバーの入口も出ない
 * - ウィジェットは学習中の受講生にだけ、AI 相談の画面以外で出る
 */
#[Group('external-api')]
class AiChatAccessTest extends TestCase
{
    use AiChatTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->useFakeAi();
    }

    /**
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function requests(AiChatConversation $conversation): array
    {
        return [
            ['get', route('ai-chat.index'), []],
            ['post', route('ai-chat.conversations.store'), ['source' => 'widget']],
            ['get', route('ai-chat.conversations.show', $conversation), []],
            ['patch', route('ai-chat.conversations.update', $conversation), ['title' => '乗っ取り']],
            ['delete', route('ai-chat.conversations.destroy', $conversation), []],
            ['post', route('ai-chat.conversations.messages.store', $conversation), ['content' => '質問']],
        ];
    }

    /**
     * 機能スイッチを OFF にして、AI 相談以外のルートを引き継いだうえで routes/web.php を読み直す
     * (ルートの登録はアプリの起動時に決まるため、config を変えるだけでは反映されない)。
     */
    private function disableAiChat(): void
    {
        config(['ai-chat.enabled' => false]);

        $routes = new RouteCollection;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'ai-chat.')) {
                $routes->add($route);
            }
        }
        Route::setRoutes($routes);
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    private function assertConversationUntouched(AiChatConversation $conversation, string $title): void
    {
        $this->assertModelExists($conversation);
        $this->assertSame($title, $conversation->refresh()->title);
        $this->assertSame(0, AiChatMessage::query()->count());
        $this->assertSame([], $this->ai->calls);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function deniedUsers(): array
    {
        return [
            'coach' => ['coach'],
            'admin' => ['admin'],
            'invited student' => ['invited'],
            'graduated student' => ['graduated'],
            'withdrawn student' => ['withdrawn'],
        ];
    }

    /**
     * @dataProvider deniedUsers
     */
    public function test_only_learning_students_can_use_ai_chat(string $kind): void
    {
        $user = match ($kind) {
            'coach' => User::factory()->coach()->inProgress()->create(),
            'admin' => User::factory()->admin()->inProgress()->create(),
            'invited' => User::factory()->student()->invited()->create(),
            'graduated' => User::factory()->student()->graduated()->create(),
            'withdrawn' => User::factory()->student()->withdrawn()->create(),
        };
        $conversation = AiChatConversation::factory()->create(['title' => '元のタイトル']);

        foreach ($this->requests($conversation) as [$method, $url, $data]) {
            $this->actingAs($user)->json($method, $url, $data)->assertForbidden();
        }

        $this->assertConversationUntouched($conversation, '元のタイトル');
        $this->assertSame(1, AiChatConversation::query()->count());
    }

    public function test_other_students_cannot_access_conversation(): void
    {
        $conversation = AiChatConversation::factory()->create(['title' => '元のタイトル']);
        $other = $this->learningStudent();

        foreach (array_slice($this->requests($conversation), 2) as [$method, $url, $data]) {
            $this->actingAs($other)->json($method, $url, $data)->assertForbidden();
        }
        $this->actingAs($other)->get(route('ai-chat.conversations.show', $conversation))->assertForbidden();

        $this->assertConversationUntouched($conversation, '元のタイトル');
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $conversation = AiChatConversation::factory()->create();

        $this->get(route('ai-chat.index'))->assertRedirect(route('login'));
        $this->get(route('ai-chat.conversations.show', $conversation))->assertRedirect(route('login'));
        $this->post(route('ai-chat.conversations.messages.store', $conversation), ['content' => 'x'])->assertRedirect(route('login'));
    }

    public function test_all_routes_return_404_when_feature_is_disabled(): void
    {
        $conversation = AiChatConversation::factory()->create(['title' => '元のタイトル']);
        $requests = $this->requests($conversation);
        $this->disableAiChat();

        $this->assertFalse(Route::has('ai-chat.index'));
        foreach ($requests as [$method, $url, $data]) {
            $this->actingAs($conversation->user)->json($method, $url, $data)->assertNotFound();
        }

        $this->assertConversationUntouched($conversation, '元のタイトル');
    }

    public function test_widget_and_sidebar_entry_follow_feature_switch(): void
    {
        $student = $this->learningStudent();
        $entry = route('ai-chat.index');

        $this->actingAs($student)->get(route('dashboard.index'))
            ->assertOk()
            ->assertSee('data-ai-chat-widget', false)
            ->assertSee($entry, false);

        $this->disableAiChat();
        $this->actingAs($student)->get(route('dashboard.index'))
            ->assertOk()
            ->assertDontSee('data-ai-chat-widget', false)
            ->assertDontSee($entry, false);
    }

    public function test_widget_is_not_shown_to_coaches_or_on_ai_chat_pages(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $this->actingAs($coach)->get(route('dashboard.index'))
            ->assertOk()
            ->assertDontSee('data-ai-chat-widget', false);

        $conversation = AiChatConversation::factory()->create();
        $this->actingAs($conversation->user)->get(route('ai-chat.conversations.show', $conversation))
            ->assertOk()
            ->assertDontSee('data-ai-chat-widget', false);
    }
}
