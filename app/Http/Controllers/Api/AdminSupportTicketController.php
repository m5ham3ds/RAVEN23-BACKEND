<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminSupportTicketController
{
    private const STATUSES = ['open', 'in_progress', 'waiting_user', 'resolved', 'closed'];

    private const TRANSITIONS = [
        'open' => ['in_progress', 'waiting_user', 'resolved', 'closed'],
        'in_progress' => ['waiting_user', 'resolved', 'closed'],
        'waiting_user' => ['in_progress', 'resolved', 'closed'],
        'resolved' => ['in_progress', 'closed'],
        'closed' => [],
    ];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:'.implode(',', self::STATUSES)],
            'category' => ['sometimes', 'string', 'in:account,billing,playback,downloads,subtitles,other'],
            'q' => ['sometimes', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $query = DB::table('support_tickets as tickets')->join('users', 'users.id', '=', 'tickets.user_id');
        if (isset($filters['status'])) {
            $query->where('tickets.status', $filters['status']);
        }
        if (isset($filters['category'])) {
            $query->where('tickets.category', $filters['category']);
        }
        if (isset($filters['q'])) {
            $needle = '%'.mb_strtolower(trim($filters['q'])).'%';
            $query->where(function ($builder) use ($needle): void {
                $builder->whereRaw('LOWER(tickets.subject) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(users.name) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$needle]);
            });
        }

        $tickets = $query->select([
            'tickets.*',
            'users.name as customer_name',
            'users.email as customer_email',
        ])->orderByDesc('tickets.last_message_at')
            ->paginate(
                (int) ($filters['per_page'] ?? config('support_tickets.admin_page_size', 25)),
                ['*'],
                'page',
                (int) ($filters['page'] ?? 1),
            );

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $tickets->getCollection()->map(fn (object $ticket): array => $this->summary($ticket, true))->values(),
                'pagination' => [
                    'current_page' => $tickets->currentPage(),
                    'last_page' => $tickets->lastPage(),
                    'per_page' => $tickets->perPage(),
                    'total' => $tickets->total(),
                ],
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $ticket): JsonResponse
    {
        $record = $this->ticketRecord($ticket);
        if ($record === null) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $this->detail($record, $request)])
            ->header('Cache-Control', 'no-store');
    }

    public function reply(Request $request, string $ticket): JsonResponse
    {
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

        $membership = $request->attributes->get('raven23_admin_membership');
        $result = DB::transaction(function () use ($ticket, $message, $membership, $request): string {
            $record = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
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
                'sender_type' => 'admin',
                'sender_user_id' => null,
                'sender_admin_membership_id' => $membership->id,
                'body' => $message,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('support_tickets')->where('id', $ticket)->update([
                'status' => 'waiting_user',
                'last_message_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('admin_announcements')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => (int) $record->user_id,
                'created_by_membership_id' => $membership->id,
                'title' => 'New reply to your RAVEN23 support request / رد جديد على طلب الدعم',
                'body' => 'RAVEN23 Support replied to request RV-'.strtoupper(substr(str_replace('-', '', (string) $ticket), -8)).'. Open Contact Support in your account to read the response. / رد فريق الدعم على طلبك. افتح صفحة الدعم في حسابك لقراءة الرد.',
                'category' => 'info',
                'status' => 'published',
                'published_at' => $now,
                'deleted_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('admin_audit_logs')->insert([
                'id' => (string) Str::uuid(),
                'actor_membership_id' => $membership->id,
                'event' => 'admin.support.ticket.replied',
                'subject_membership_id' => null,
                'metadata' => json_encode(['ticket_id' => $ticket], JSON_THROW_ON_ERROR),
                'ip_fingerprint' => hash_hmac('sha256', 'ip:'.(string) ($request->ip() ?: 'unknown'), (string) config('app.key')),
                'created_at' => $now,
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
                'message' => 'Resolved or closed tickets cannot receive replies.',
            ], 409)->header('Cache-Control', 'no-store');
        }

        return response()->json(['success' => true, 'data' => $this->detail($this->ticketRecord($ticket), $request)])
            ->header('Cache-Control', 'no-store');
    }

    public function updateStatus(Request $request, string $ticket): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', self::STATUSES)],
        ]);
        $membership = $request->attributes->get('raven23_admin_membership');

        $result = DB::transaction(function () use ($ticket, $data, $membership, $request): array {
            $record = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
            if ($record === null) {
                return ['result' => 'not_found'];
            }
            $targetStatus = $data['status'];
            if (! in_array($targetStatus, self::TRANSITIONS[$record->status] ?? [], true)) {
                return ['result' => 'invalid_transition', 'current' => $record->status];
            }

            $now = now('UTC');
            $closedAt = in_array($targetStatus, ['resolved', 'closed'], true) ? $now : null;
            DB::table('support_tickets')->where('id', $ticket)->update([
                'status' => $targetStatus,
                'closed_at' => $closedAt,
                'updated_at' => $now,
            ]);
            DB::table('admin_audit_logs')->insert([
                'id' => (string) Str::uuid(),
                'actor_membership_id' => $membership->id,
                'event' => 'admin.support.ticket.status_changed',
                'subject_membership_id' => null,
                'metadata' => json_encode([
                    'ticket_id' => $ticket,
                    'from' => $record->status,
                    'to' => $targetStatus,
                ], JSON_THROW_ON_ERROR),
                'ip_fingerprint' => hash_hmac('sha256', 'ip:'.(string) ($request->ip() ?: 'unknown'), (string) config('app.key')),
                'created_at' => $now,
            ]);
            $statusLabels = [
                'in_progress' => ['in progress / قيد المعالجة', 'قيد المعالجة'],
                'waiting_user' => ['waiting for you / بانتظارك', 'بانتظارك'],
                'resolved' => ['resolved / تم الحل', 'تم الحل'],
                'closed' => ['closed / مغلقة', 'مغلقة'],
            ];
            [$statusLabel, $statusArabic] = $statusLabels[$targetStatus];
            $reference = 'RV-'.strtoupper(substr(str_replace('-', '', (string) $ticket), -8));
            DB::table('admin_announcements')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => (int) $record->user_id,
                'created_by_membership_id' => $membership->id,
                'title' => 'Your RAVEN23 support request status changed / تم تحديث حالة طلب الدعم',
                'body' => 'RAVEN23 Support updated request '.$reference.'. Status: '.$statusLabel.'. Open Contact Support in your account for details. / حدّث فريق الدعم حالة طلبك إلى '.$statusArabic.'. افتح صفحة الدعم في حسابك لمعرفة التفاصيل.',
                'category' => 'info',
                'status' => 'published',
                'published_at' => $now,
                'deleted_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return ['result' => 'updated'];
        });

        if ($result['result'] === 'not_found') {
            return $this->notFound();
        }
        if ($result['result'] === 'invalid_transition') {
            return response()->json([
                'success' => false,
                'code' => 'support_ticket_invalid_transition',
                'message' => 'The requested ticket status transition is not allowed.',
                'current_status' => $result['current'],
            ], 422)->header('Cache-Control', 'no-store');
        }

        return response()->json(['success' => true, 'data' => $this->summary($this->ticketRecord($ticket), true)])
            ->header('Cache-Control', 'no-store');
    }

    private function ticketRecord(string $ticket): ?object
    {
        return DB::table('support_tickets as tickets')
            ->join('users', 'users.id', '=', 'tickets.user_id')
            ->where('tickets.id', $ticket)
            ->select(['tickets.*', 'users.name as customer_name', 'users.email as customer_email'])
            ->first();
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
            ...$this->summary($ticket, true),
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

    private function summary(object $ticket, bool $includeCustomer = false): array
    {
        $data = [
            'id' => (string) $ticket->id,
            'reference' => 'RV-'.strtoupper(substr(str_replace('-', '', (string) $ticket->id), -8)),
            'category' => (string) $ticket->category,
            'subject' => (string) $ticket->subject,
            'status' => (string) $ticket->status,
            'last_message_at' => $ticket->last_message_at,
            'closed_at' => $ticket->closed_at,
            'created_at' => $ticket->created_at,
            'updated_at' => $ticket->updated_at,
        ];
        if ($includeCustomer) {
            $data['customer'] = ['name' => (string) $ticket->customer_name, 'email' => (string) $ticket->customer_email];
        }

        return $data;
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

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Support ticket not found.'], 404)
            ->header('Cache-Control', 'no-store');
    }
}
