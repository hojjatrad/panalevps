<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Client;

use App\Exceptions\ApiException;
use App\Http\Presenters\ClientPresenter;
use App\Models\Faq;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketMessage;
use App\Models\Tutorial;
use App\Repositories\ContentRepository;
use App\Repositories\TicketRepository;
use App\Services\Security\ClientSession;
use App\Services\Support\TicketService;
use App\Telegram\Handlers\AccountHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/** تیکت، آموزش و سؤالات متداول. */
final class SupportController
{
    public function __construct(private readonly TicketRepository $rows, private readonly TicketService $tickets, private readonly ContentRepository $content) {}

    public function index(ClientSession $session): JsonResponse
    {
        return response()->json(['tickets' => $this->rows->recent($session->user, 50)->load('department')->map(fn (Ticket $t): array => ClientPresenter::ticket($t)), 'departments' => $this->rows->departments($session->user->bot_id)->map(fn (TicketDepartment $d): array => ['id' => $d->id, 'name' => $d->name])]);
    }

    public function show(ClientSession $session, int $id): JsonResponse
    {
        return $this->answer($this->find($session, $id));
    }

    public function store(Request $request, ClientSession $session): JsonResponse
    {
        $data = $request->validate(['body' => ['nullable', 'required_without:file', 'string', 'max:3500'], 'department_id' => ['nullable', 'integer'], 'service_id' => ['nullable', 'integer'], 'file' => ['nullable', 'file', 'max:8192']], [], ['body' => 'متن پیام', 'file' => 'فایل']);
        $service = ! empty($data['service_id']) ? $session->service((int) $data['service_id'])->id : null;
        $ticket = $this->tickets->open($session->user, isset($data['department_id']) ? (int) $data['department_id'] : null, (string) ($data['body'] ?? ''), $this->file($request), serviceId: $service);

        return $this->answer($ticket, 201);
    }

    public function reply(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $data = $request->validate(['body' => ['nullable', 'required_without:file', 'string', 'max:3500'], 'file' => ['nullable', 'file', 'max:8192']], [], ['body' => 'متن پیام', 'file' => 'فایل']);
        $ticket = $this->find($session, $id);
        $this->tickets->userReply($ticket, $session->user, (string) ($data['body'] ?? ''), $this->file($request));

        return $this->answer($ticket);
    }

    public function close(ClientSession $session, int $id): JsonResponse
    {
        $ticket = $this->find($session, $id);
        $this->tickets->close($ticket, 'user');

        return $this->answer($ticket);
    }

    public function rate(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $ticket = $this->find($session, $id);
        $this->tickets->rate($ticket, (int) $request->validate(['stars' => ['required', 'integer', 'between:1,5']])['stars']);

        return $this->answer($ticket);
    }

    public function help(ClientSession $session): JsonResponse
    {
        $bot = $session->user->bot_id;
        $have = $this->content->systems($bot);

        return response()->json([
            'systems' => array_values(array_map(fn (string $key): array => ['key' => $key, 'emoji' => AccountHandler::OS[$key][0], 'name' => AccountHandler::OS[$key][1]], array_values(array_intersect(array_keys(AccountHandler::OS), $have)))),
            'tutorials' => $this->content->tutorials($bot)->map(fn (Tutorial $t): array => ClientPresenter::tutorial($t)), 'faqs' => $this->content->faqs($bot)->map(fn (Faq $f): array => ClientPresenter::faq($f)),
        ]);
    }

    /** @return array{type:string, path:string}|null */
    private function file(Request $request): ?array
    {
        $file = $request->file('file');

        return $file instanceof UploadedFile ? $this->tickets->store($file) : null;
    }

    private function find(ClientSession $session, int $id): Ticket
    {
        return $this->rows->own($session->user, $id) ?? throw ApiException::notFound('این تیکت');
    }

    private function answer(Ticket $ticket, int $status = 200): JsonResponse
    {
        return response()->json(['ticket' => [...ClientPresenter::ticket($ticket->loadMissing('department')), 'messages' => $this->rows->messages($ticket, 100)->map(fn (TicketMessage $m): array => ClientPresenter::message($m))]], $status);
    }
}
