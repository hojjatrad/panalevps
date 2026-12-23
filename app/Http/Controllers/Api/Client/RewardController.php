<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Client;

use App\Exceptions\ApiException;
use App\Http\Presenters\ClientPresenter;
use App\Models\Campaign;
use App\Models\CampaignEntry;
use App\Services\Marketing\CampaignService;
use App\Services\Security\ClientSession;
use Illuminate\Http\JsonResponse;

/** جایزه‌ها: گردونه، قرعه‌کشی و جایزه عضویت. */
final class RewardController
{
    private const TYPES = ['wheel', 'join_reward', 'lottery'];

    public function __construct(private readonly CampaignService $campaigns) {}

    public function index(ClientSession $session): JsonResponse
    {
        return response()->json(['rewards' => $this->campaigns->live($session->user->bot_id, ...self::TYPES)->map(fn (Campaign $c): array => $this->one($session, $c))]);
    }

    /** چرخاندن گردونه یا گرفتن جایزه عضویت؛ جایزه را سرور انتخاب می‌کند. */
    public function claim(ClientSession $session, int $id): JsonResponse
    {
        $campaign = $this->campaigns->live($session->user->bot_id, 'wheel', 'join_reward')->firstWhere('id', $id) ?? throw ApiException::notFound('این جایزه');
        $entry = $campaign->type === 'wheel' ? $this->campaigns->spin($session->user, $campaign) : $this->campaigns->claimJoin($session->user, $campaign);

        return response()->json(['won' => $entry->is_winner, 'prize' => $entry->result, 'index' => $entry->prize_index, 'balance' => (int) $session->user->fresh()?->balance, 'reward' => $this->one($session, $campaign)]);
    }

    /** @return array<string,mixed> */
    private function one(ClientSession $session, Campaign $c): array
    {
        $mine = CampaignEntry::query()->where('campaign_id', $c->id)->where('user_id', $session->user->id);

        return ['id' => $c->id, 'type' => $c->type, 'name' => $c->name, 'description' => $c->description, 'ends_at' => ClientPresenter::time($c->active_until)] + match ($c->type) {
            'wheel' => ['prizes' => $this->campaigns->prizes($c)->pluck('label'), 'can_claim' => $this->campaigns->wheelKey($session->user, $c) !== null],
            'join_reward' => ['amount' => (int) $c->option('amount'), 'channel_url' => (string) $c->option('link') ?: 'https://t.me/'.ltrim((string) $c->option('chat_id'), '@'), 'can_claim' => ! $mine->exists()],
            default => ['tickets' => $mine->count(), 'min_order' => (int) $c->option('min_order'), 'winners' => (int) $c->option('winners', 1), 'can_claim' => false],
        };
    }
}
