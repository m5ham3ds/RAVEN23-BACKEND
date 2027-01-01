<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SupportTicketController
{
    private const CATEGORIES = ['account', 'billing', 'playback', 'downloads', 'subtitles', 'other'];

    public function index(Request $request): JsonResponse
    {
        if ($response = $this->rejectGuestUser($request)) {
            return $response;
        }
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $tickets = DB::table('support_tickets')
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->orderByDesc('last_message_at')
            ->paginate((int) ($filters['per_page'] ?? config('support_tickets.user_page_size', 20)), ['*'], 'page', (int) ($filters['page'] ?? 1));

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $tickets->getCollection()->map(fn (object $ticket): array => $this->summary($ticket))->values(),
                'pagination' => [
                    'current_page' => $tickets->currentPage(),
                    'last_page' => $tickets->lastPage(),
                    'per_page' => $tickets->perPage(),
                    'total' => $tickets->total(),
                ],
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        if ($response = $this->rejectOversizedPayload($request)) {
            return $response;
        }

        $user = $request->user();
        if ($user === null || (bool) $user->is_guest) {
            return $this->forbidden('Support tickets require a signed-in account.');
        }

        $data = $request->validate([
            'category' => ['required', 'string', 'in:'.implode(',', self::CATEGORIES)],
            'subject' => ['required', 'string', 'min:5', 'max:120', 'not_regex:/<[^>]*>/u'],
            'message' => ['required', 'string', 'min:10', 'max:'.(int) config('support_tickets.max_message_chars', 4000), 'not_regex:/<[^>]*>/u'],
        ]);
        $subject = trim($data['subject']);
        $message = trim($data['message']);
        if ($subject === '' || $message === '') {
            return response()->json(['success' => false, 'message' => 'A subject and message are required.'], 422)
                ->header('Cache-Control', 'no-store');
        }

        $ticketId = (string) Str::uuid();
        $now = now('UTC');
        DB::transaction(function () use ($ticketId, $user, $data, $subject, $message, $now): void {
            DB::table('support_tickets')->insert([
                'id' => $ticketId,
                'user_id' => $user->getAuthIdentifier(),
                'category' => $data['category'],
                'subject' => $subject,
                'status' => 'open',
                'last_message_at' => $now,
                'closed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('support_ticket_messages')->insert([
                'id' => (string) Str::uuid(),
                'ticket_id' => $ticketId,
                'sender_type' => 'user',
                'sender_user_id' => $user->getAuthIdentifier(),
                'sender_admin_membership_id' => null,
                'body' => $message,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $ticket = DB::table('support_tickets')->where('id', $ticketId)->first();

        return response()->json(['success' => true, 'data' => $this->detail($ticket, $request)], 201)
            ->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $ticket): JsonResponse
    {
        if ($response = $this->rejectGuestUser($request)) {
            return $response;
        }
        $record = DB::table('support_tickets')
            ->where('id', $ticket)
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->first();
        if ($record === null) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $this->detail($record, $request)])
            ->header('Cache-Control', 'no-store');
    }

    public function reply(Request $request, string $ticket): JsonResponse
    {
        if ($response = $this->rejectGuestUser($request)) {
            return $response;
        }
        if ($response = $this->rejectOversizedPayload($request)) {
            return $response;
        }

        $data = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:'.(int) config('support_tickets.max_message_chars', 4000), 'not_regex:/<[^>]*>/u'],
        ]);
        $message = trim($data['message']);
        if ($message === '') {
            return response()->json(['success' => false, 'message' => 'A message is required.'], 422)
                ->header('Cache-Control', 'no-store');
        }

        $result = DB::transaction(function () use ($request, $ticket, $message): string {
            $record = DB::table('support_tickets')
                ->where('id', $ticket)
                ->where('user_id', $request->user()->getAuthIdentifier())
                ->lockForUpdate()
                ->first();
            if ($record === null) {
                return 'not_found';
            }
            if (in_array($record->status, ['resolved', 'closed'], true)) {
                return 'not_replyable';
            }

            $now = now('UTC');
            DB::table('support_ticket_messages')->insert([
                'id' => (string) Str::uuid(),
                'ticket_id' => $ticket,
                'sender_type' => 'user',
                'sender_user_id' => $request->user()->getAuthIdentifier(),
                'sender_admin_membership_id' => null,
                'body' => $message,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('support_tickets')->where('id', $ticket)->update([
                'status' => $record->status === 'waiting_user' ? 'in_progress' : $record->status,
                'last_message_at' => $now,
                'updated_at' => $now,
            ]);

            return 'created';
        });

        if ($result === 'not_found') {
            return $this->notFound();
        }
        if ($result === 'not_replyable') {
            return response()->json([
                'success' => false,
                'code' => 'support_ticket_not_replyable',
                'message' => 'This ticket is resolved or closed. Create a new ticket for further help.',
            ], 409)->header('Cache-Control', 'no-store');
        }

        $record = DB::table('support_tickets')->where('id', $ticket)->first();

        return response()->json(['success' => true, 'data' => $this->detail($record, $request)])
            ->header('Cache-Control', 'no-store');
    }

    private function detail(object $ticket, Request $request): array
    {
        $messages = DB::table('support_ticket_messages as messages')
            ->leftJoin('users as sender_users', 'sender_users.id', '=', 'messages.sender_user_id')
            ->where('messages.ticket_id', $ticket->id)
            ->orderBy('messages.created_at')
            ->orderBy('messages.id')
            ->paginate(
                (int) config('support_tickets.message_page_size', 50),
                ['messages.id', 'messages.sender_type', 'messages.body', 'messages.created_at', 'sender_users.name as sender_name'],
                'message_page',
                max(1, (int) $request->query('message_page', 1)),
            );

        return [
            ...$this->summary($ticket),
            'messages' => $messages->getCollection()->map(static fn (object $message): array => [
                'id' => (string) $message->id,
                'sender_type' => (string) $message->sender_type,
                'sender_label' => $message->sender_type === 'admin' ? 'RAVEN23 Support' : (string) ($message->sender_name ?? 'Account removed'),
                'body' => (string) $message->body,
                'created_at' => $message->created_at,
            ])->values(),
            'messages_pagination' => [
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(),
                'total' => $messages->total(),
            ],
            'can_reply' => ! in_array($ticket->status, ['resolved', 'closed'], true),
        ];
    }

    private function summary(object $ticket): array
    {
        $compactId = strtoupper(substr(str_replace('-', '', (string) $ticket->id), -8));

        return [
            'id' => (string) $ticket->id,
            'reference' => 'RV-'.$compactId,
            'category' => (string) $ticket->category,
            'subject' => (string) $ticket->subject,
            'status' => (string) $ticket->status,
            'last_message_at' => $ticket->last_message_at,
            'closed_at' => $ticket->closed_at,
            'created_at' => $ticket->created_at,
            'updated_at' => $ticket->updated_at,
        ];
    }

    private function rejectGuestUser(Request $request): ?JsonResponse
    {
        if ((bool) $request->user()->is_guest) {
            return $this->forbidden('Support tickets require a signed-in account.');
        }

        return null;
    }

    private function rejectOversizedPayload(Request $request): ?JsonResponse
    {
        if (strlen($request->getContent()) <= (int) config('support_tickets.max_body_bytes', 8192)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'code' => 'support_ticket_payload_too_large',
            'message' => 'The support message exceeds the accepted request size.',
        ], 413)->header('Cache-Control', 'no-store');
    }

    private function forbidden(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 403)
            ->header('Cache-Control', 'no-store');
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Support ticket not found.'], 404)
            ->header('Cache-Control', 'no-store');
    }
}
