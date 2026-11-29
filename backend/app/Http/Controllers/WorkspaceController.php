<?php

namespace App\Http\Controllers;

use App\Http\Requests\ResourceRequest;
use App\Http\Resources\WorkspaceResource;
use App\Models\AssistantProposal;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\CalendarEvent;
use App\Models\CalendarEventException;
use App\Models\Category;
use App\Models\DailyCheckin;
use App\Models\FocusSession;
use App\Models\Goal;
use App\Models\Habit;
use App\Models\HabitEntry;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Models\UserDiscoveryState;
use App\Models\UserSetting;
use App\Policies\OwnedResourcePolicy;
use App\Services\AuditLogger;
use App\Services\CalendarBooking;
use App\Services\HabitStreaks;
use App\Services\PrayerTimes;
use App\Services\Ramadan;
use App\Services\TaskScheduleException;
use App\Services\TaskScheduler;
use App\Services\TaskSessionWriter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkspaceController extends Controller
{
    public const DASHBOARD_WIDGETS = ['today', 'intelligence', 'suggestions', 'stats', 'progress', 'next_moves', 'agenda', 'focus_time', 'checkin', 'deadlines', 'habits', 'goals', 'actions', 'focus', 'weekly', 'review'];

    /** Sections of the top of Today (V22; "focus" since V24). "now" can be moved but never hidden. */
    public const TODAY_SECTIONS = ['now', 'checkin', 'strip', 'top3', 'progress', 'focus', 'habits', 'copilot', 'suggestions'];

    /** How long a client's Idempotency-Key is remembered. */
    private const IDEMPOTENCY_SECONDS = 600;

    public const MODELS = ['tasks' => Task::class, 'projects' => Project::class, 'categories' => Category::class, 'events' => CalendarEvent::class, 'goals' => Goal::class, 'habits' => Habit::class];

    private function model(string $resource): string
    {
        abort_unless(isset(self::MODELS[$resource]), 404);

        return self::MODELS[$resource];
    }

    /**
     * @param  bool  $lock  read the row FOR UPDATE (inside a transaction that already holds the user lock): every value a write depends on is
     *                      then read after any concurrent writer of this row has committed
     */
    private function owned(Request $request, string $resource, int $id, bool $lock = false): Model
    {
        $record = $this->model($resource)::where('user_id', $request->user()->id)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
        abort_unless((new OwnedResourcePolicy)->view($request->user(), $record), 403);

        return $record;
    }

    public function index(Request $request, string $resource): mixed
    {
        $query = $this->model($resource)::where('user_id', $request->user()->id);
        if ($request->filled('search')) {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(mb_substr($request->string('search'), 0, 200))).'%';
            $query->where(fn ($q) => $q->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term])->orWhereRaw("LOWER(COALESCE(description, '')) LIKE ? ESCAPE '!'", [$term]));
        }
        if ($resource === 'tasks') {
            if ($request->filled('status')) {
                $query->where('status', $request->string('status'));
            }
            if ($request->filled('priority')) {
                $query->where('priority', $request->string('priority'));
            }
            if ($request->filled('project_id')) {
                $query->where('project_id', $request->integer('project_id'));
            }
            if ($request->filled('goal_id')) {
                $query->where('goal_id', $request->integer('goal_id'));
            }
            if ($request->filled('category_id')) {
                $query->where('category_id', $request->integer('category_id'));
            }
            if ($request->filled('due')) {
                $tz = $request->user()->timezone();
                $dayStart = CarbonImmutable::now($tz)->startOfDay();
                $open = fn ($q) => $q->whereNotIn('status', ['completed', 'cancelled']);
                match ($request->string('due')->toString()) {
                    'overdue' => $open($query)->where('due_at', '<', now()),
                    'today' => $query->where('due_at', '>=', $dayStart->utc())->where('due_at', '<', $dayStart->addDay()->utc()),
                    'week' => $open($query)->where('due_at', '>=', $dayStart->utc())->where('due_at', '<', $dayStart->addDays(7)->utc()),
                    'none' => $query->whereNull('due_at'),
                    'open' => $open($query),
                    default => null,
                };
            }
        }
        if ($resource === 'events') {
            $request->validate(['from' => 'sometimes|date', 'to' => 'sometimes|date|after:from']);
            if ($request->filled('from')) {
                $query->where('ends_at', '>', $request->date('from'));
            } if ($request->filled('to')) {
                $query->where('starts_at', '<', $request->date('to'));
            }
        }
        $sort = $request->input('sort');
        match (true) {
            $sort === 'title' => $query->orderBy('title'),
            $sort === 'updated_at' => $query->orderByDesc('updated_at'),
            $sort === 'due_at' && in_array($resource, ['tasks', 'projects', 'goals']) => $query->orderByRaw('due_at IS NULL, due_at ASC'),
            $sort === 'priority' && $resource === 'tasks' => $query->orderByRaw("CASE WHEN status IN ('completed', 'cancelled') THEN 1 ELSE 0 END")->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")->orderByRaw('due_at IS NULL, due_at ASC'),
            $resource === 'events' => $query->orderBy('starts_at'),
            default => $query->orderByDesc('created_at'),
        };
        $page = $query->orderByDesc('id')->paginate(min(100, max(1, $request->integer('per_page', 50))));
        if ($resource === 'habits') {
            $ids = $page->pluck('id');
            $today = CarbonImmutable::now($request->user()->timezone())->startOfDay();
            $entries = HabitEntry::whereIn('habit_id', $ids)->where('date', '>=', $today->subDays(400)->toDateString())->get()->groupBy('habit_id');
            $streaks = app(HabitStreaks::class);
            $weekStart = $request->user()->weekStartDay();
            $page->getCollection()->each(function ($habit) use ($entries, $streaks, $today, $weekStart) {
                $habitEntries = $entries->get($habit->id, collect());
                $habit->setAttribute('entries', $habitEntries->map(fn ($entry) => ['date' => substr((string) $entry->date, 0, 10)])->values());
                $habit->forceFill($streaks->calculate($habitEntries->map(fn ($entry) => substr((string) $entry->date, 0, 10)), $habit->recurrence, $today, $weekStart));
            });
        }

        if ($resource === 'tasks') {
            app(TaskScheduler::class)->attachSchedules($request->user()->id, $page->getCollection());
        }

        return WorkspaceResource::collection($page);
    }

    public function show(Request $request, string $resource, int $id): WorkspaceResource
    {
        $record = $this->owned($request, $resource, $id);
        if ($resource === 'tasks') {
            app(TaskScheduler::class)->attachSchedules($request->user()->id, collect([$record]));
        }

        return new WorkspaceResource($record);
    }

    public function store(ResourceRequest $request, string $resource): JsonResponse
    {
        // A task queued offline may be sent twice (lost response, retry): the device's id returns the first one.
        $replay = fn () => $resource === 'tasks' && $request->filled('client_id')
            ? Task::where('user_id', $request->user()->id)->where('client_id', $request->input('client_id'))->first()
            : null;
        if ($existing = $replay()) {
            return $this->replayed($request, $existing);
        }
        try {
            [$saved, $replayed] = $this->save($request, $resource, null);

            return $replayed ? $this->replayHeader($saved->response()) : $saved->response()->setStatusCode(201);
        } catch (UniqueConstraintViolationException $e) {
            $existing = $replay();
            if (! $existing) {
                throw $e;
            }

            return $this->replayed($request, $existing);
        }
    }

    public function update(ResourceRequest $request, string $resource, int $id): WorkspaceResource|JsonResponse
    {
        [$saved, $replayed] = $this->save($request, $resource, $id);

        return $replayed ? $this->replayHeader($saved->response()) : $saved;
    }

    /** A task that was already created (same client_id): returned as it is, with its schedule when the request asked for one. */
    private function replayed(ResourceRequest $request, Model $existing): JsonResponse
    {
        if ($request->has('schedule') && $existing instanceof Task) {
            app(TaskScheduler::class)->attachSchedules($request->user()->id, collect([$existing]));
        }

        return (new WorkspaceResource($existing))->response()->setStatusCode(200);
    }

    private function replayHeader(JsonResponse $response): JsonResponse
    {
        return $response->setStatusCode(200)->header('Idempotent-Replay', 'true');
    }

    /**
     * Lock order across the app is: user row, proposal row, task rows (ascending id), calendar rows. This method takes the user row first, then
     * reads the task FOR UPDATE and only updates that one row, so it follows that order and cannot deadlock with plan acceptance (user, proposal, tasks) or with the
     * assistant (proposal, tasks). Its UPDATE of the task row also queues behind a scheduler that holds the task's FOR UPDATE lock.
     *
     * A task request with a `schedule` key (one-step save) runs inside CalendarBooking::run instead: the same user lock, then the task row
     * FOR UPDATE, then the calendar rows, all in the one transaction that also writes the task fields, so a refused time saves nothing.
     *
     * @return array{0: WorkspaceResource, 1: bool} the resource and whether it is the replay of an earlier Idempotency-Key request
     */
    private function save(ResourceRequest $request, string $resource, ?int $id): array
    {
        $data = $request->validated();
        $withSchedule = $resource === 'tasks' && array_key_exists('schedule', $data);
        $schedule = $data['schedule'] ?? null;
        unset($data['schedule']);
        $key = $withSchedule ? $this->idempotencyKey($request) : null;
        $replayed = false;

        $body = function () use ($request, $resource, $id, $data, $withSchedule, $schedule, $key, &$replayed) {
            $model = $this->model($resource);
            $cacheKey = $key ? 'task-schedule-idempotency:'.$request->user()->id.':'.hash('sha256', $request->method().' '.($id ?? 'new').' '.$key) : null;
            $bodyHash = $cacheKey ? hash('sha256', json_encode($this->normalised($request->all()))) : null;
            if ($cacheKey && is_array($first = Cache::get($cacheKey))) {
                if ($first['hash'] !== $bodyHash) {
                    $message = 'This Idempotency-Key was already used with a different request.';

                    throw new TaskScheduleException('idempotency_key_reused', $message, 422, ['errors' => ['idempotency_key' => [$message]]]);
                }
                if ($firstTask = Task::where('user_id', $request->user()->id)->find($first['id'])) {
                    // Resent request (lost response, offline queue): the first one's result, nothing is written again.
                    $replayed = true;
                    app(TaskScheduler::class)->attachSchedules($request->user()->id, collect([$firstTask]));

                    return new WorkspaceResource($firstTask);
                }
            }
            // A task is read FOR UPDATE: whether it was complete, its completed_at and the values Eloquent compares to find the dirty fields
            // must be the committed ones, not a copy read while another writer still held the row.
            $record = $id ? $this->owned($request, $resource, $id, lock: $resource === 'tasks') : new $model;
            $wasComplete = $record->status === 'completed';
            if ($resource === 'tasks' && isset($data['status'])) {
                $data['completed_at'] = $data['status'] === 'completed' ? ($record->completed_at ?? now()) : null;
            }
            $record->fill($data);
            $record->user_id = $request->user()->id;
            $record->save();
            if ($resource === 'tasks' && ! $wasComplete && $record->status === 'completed') {
                $record->createNextOccurrence();
            }
            if ($withSchedule) {
                // After the fields (the session's default length is the estimate as just saved), before the response; a throw rolls the task back too.
                app(TaskSessionWriter::class)->apply($request->user(), $record, $schedule, array_key_exists('estimated_minutes', $data));
            }
            if ($cacheKey) {
                Cache::put($cacheKey, ['id' => $record->id, 'hash' => $bodyHash], self::IDEMPOTENCY_SECONDS);
            }

            $saved = $record->fresh();
            if ($resource === 'tasks') {
                app(TaskScheduler::class)->attachSchedules($request->user()->id, collect([$saved]));
                if ($withSchedule && $saved->scheduled_start !== null) {
                    // syncPlannedWindow only runs after commit; the response shows the window it is about to write (same rule, read from the sessions).
                    $sessions = app(TaskScheduler::class)->activeSessionsQuery($request->user()->id, $saved->id)->get(['starts_at', 'ends_at']);
                    $saved->setAttribute('scheduled_start', $sessions->min('starts_at'))->setAttribute('scheduled_end', $sessions->max('ends_at'));
                }
            }

            return new WorkspaceResource($saved);
        };

        if ($withSchedule) {
            $result = app(CalendarBooking::class)->run($request->user(), [$id], fn () => $body());
        } else {
            $result = DB::transaction(function () use ($request, $body) {
                User::lockForOrdering($request->user()->id);

                return $body();
            });
        }

        return [$result, $replayed];
    }

    /** @param  array<mixed>  $value */
    private function normalised(array $value): array
    {
        ksort($value);

        return array_map(fn ($v) => is_array($v) && ! array_is_list($v) ? $this->normalised($v) : $v, $value);
    }

    /** The optional Idempotency-Key header (at most 100 characters). */
    private function idempotencyKey(Request $request): ?string
    {
        $key = $request->header('Idempotency-Key');
        if ($key === null || $key === '') {
            return null;
        }
        if (mb_strlen($key) > 100) {
            throw ValidationException::withMessages(['idempotency_key' => ['The Idempotency-Key header may be at most 100 characters.']]);
        }

        return $key;
    }

    /**
     * Deleting a row also writes the rows that reference it (ON DELETE SET NULL: a task's calendar sessions, focus sessions and integration link;
     * a project's, category's or goal's tasks). So it follows the app's lock order like any other write: the user row first, then the row
     * itself, inside one transaction. Without the user lock the delete locked the task and then the referencing rows, the reverse of paths that
     * lock those rows first (an EMC event locks the link, then the task), which PostgreSQL ends as a deadlock.
     */
    public function destroy(Request $request, string $resource, int $id): JsonResponse
    {
        DB::transaction(function () use ($request, $resource, $id) {
            User::lockForOrdering($request->user()->id);
            $this->owned($request, $resource, $id, lock: true)->delete();
        });

        return response()->json(['message' => 'Deleted.']);
    }

    public function habitEntry(Request $request, int $id): JsonResponse
    {
        $habit = $this->owned($request, 'habits', $id);
        // "Today" is the user's day in their own timezone; the app's default timezone (UTC) would reject a habit logged
        // early in the local day for anyone ahead of UTC.
        $today = CarbonImmutable::now($request->user()->timezone())->toDateString();
        $data = $request->validate(['date' => 'required|date_format:Y-m-d|before_or_equal:'.$today, 'completed' => 'required|boolean']);
        if ($data['completed']) {
            HabitEntry::firstOrCreate(['habit_id' => $habit->id, 'date' => $data['date']]);
        } else {
            HabitEntry::where('habit_id', $habit->id)->where('date', $data['date'])->delete();
        }

        return response()->json(['message' => 'Saved.']);
    }

    /** What a settings row starts with when GET /api/settings creates it. */
    private const FIRST_SETTINGS = ['language' => 'en', 'theme' => 'system', 'timezone' => 'Europe/Amsterdam', 'work_start' => '09:00', 'work_end' => '17:00', 'break_minutes' => 10, 'work_days' => [1, 2, 3, 4, 5]];

    public function settings(Request $request): JsonResponse
    {
        $prefs = UserSetting::firstOrCreate(['user_id' => $request->user()->id], ['preferences' => self::FIRST_SETTINGS])->preferences;

        return response()->json($this->withDefaults($request->user(), $prefs));
    }

    /**
     * The stored preferences plus a value for every key the screens read. A row created at signup holds only the zone, language and
     * first-run flags, so the work week and theme are filled here; the zone, when missing, is the one the account really uses.
     *
     * @param  array<string, mixed>  $prefs
     * @return array<string, mixed>
     */
    private function withDefaults(User $user, array $prefs): array
    {
        return $prefs + ['timezone' => $user->timezone()] + array_diff_key(self::FIRST_SETTINGS, ['timezone' => true]) + User::PREFERENCE_DEFAULTS;
    }

    /**
     * Validation for the per-device top of Today. Written per device because `distinct` with a wildcard would compare
     * the phone's sections with the desktop's.
     *
     * @return array<string, string>
     */
    private static function todayLayoutRules(): array
    {
        $rules = ['today_layout' => 'sometimes|array:phone,desktop'];
        foreach (['phone', 'desktop'] as $device) {
            $rules += [
                "today_layout.{$device}" => 'array:order,hidden',
                "today_layout.{$device}.order" => 'sometimes|array|max:'.count(self::TODAY_SECTIONS),
                "today_layout.{$device}.order.*" => 'distinct|in:'.implode(',', self::TODAY_SECTIONS),
                "today_layout.{$device}.hidden" => 'sometimes|array|max:'.(count(self::TODAY_SECTIONS) - 1),
                "today_layout.{$device}.hidden.*" => 'distinct|in:'.implode(',', array_diff(self::TODAY_SECTIONS, ['now'])),
            ];
        }

        return $rules;
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['language' => 'sometimes|in:en,ar,nl', 'theme' => 'sometimes|in:light,dark,system', 'discovery' => 'sometimes|array:hints_enabled', 'discovery.hints_enabled' => 'sometimes|boolean', 'timezone' => 'sometimes|timezone', 'work_start' => 'sometimes|date_format:H:i', 'work_end' => 'sometimes|date_format:H:i', 'break_minutes' => 'sometimes|integer|min:0|max:60', 'work_days' => 'sometimes|array|min:1|max:7', 'work_days.*' => 'integer|min:0|max:6', 'week_start' => 'sometimes|integer|between:0,6', 'onboarding' => 'sometimes|in:pending,done', 'ui_mode' => 'sometimes|in:simple,full', 'calendar_system' => 'sometimes|in:gregorian,hijri', 'hijri_offset' => 'sometimes|integer|between:-2,2', 'prayer_enabled' => 'sometimes|boolean', 'prayer_lat' => 'nullable|numeric|between:-90,90', 'prayer_lng' => 'nullable|numeric|between:-180,180', 'prayer_method' => 'sometimes|in:'.implode(',', array_keys(PrayerTimes::METHODS)), 'prayer_asr' => 'sometimes|in:standard,hanafi', 'prayer_before' => 'sometimes|integer|between:0,60', 'prayer_after' => 'sometimes|integer|between:0,90', 'jumuah_after' => 'sometimes|integer|between:30,180', 'ramadan_mode' => 'sometimes|in:'.implode(',', Ramadan::MODES), 'ramadan_work_start' => 'sometimes|date_format:H:i', 'ramadan_work_end' => 'sometimes|date_format:H:i', 'iftar_minutes' => 'sometimes|integer|between:15,120', 'time_format' => 'sometimes|in:12,24', 'notifications' => 'sometimes|boolean', 'quiet_start' => 'nullable|date_format:H:i', 'quiet_end' => 'nullable|date_format:H:i', 'widgets' => 'sometimes|array|max:10', 'widgets.*' => 'in:tasks,timeline,focus,insights', 'dashboard' => 'sometimes|array:order,hidden', 'dashboard.order' => 'sometimes|array|max:'.count(self::DASHBOARD_WIDGETS), 'dashboard.order.*' => 'distinct|in:'.implode(',', self::DASHBOARD_WIDGETS), 'dashboard.hidden' => 'sometimes|array|max:'.count(self::DASHBOARD_WIDGETS), 'dashboard.hidden.*' => 'distinct|in:'.implode(',', self::DASHBOARD_WIDGETS), 'focus_block_minutes' => 'sometimes|integer|min:15|max:180', 'daily_focus_limit' => 'nullable|integer|min:30|max:900', 'daily_focus_goal' => 'nullable|integer|min:10|max:720', 'focus_start' => 'nullable|date_format:H:i', 'focus_end' => 'nullable|date_format:H:i', 'assistant_external' => 'sometimes|boolean', 'ai_connected_data' => 'sometimes|boolean', 'voice_input' => 'sometimes|boolean', 'checkins_enabled' => 'sometimes|boolean', 'buffer_minutes' => 'sometimes|integer|min:0|max:60', 'study_start' => 'nullable|date_format:H:i', 'study_end' => 'nullable|date_format:H:i|required_with:study_start', 'personal_start' => 'nullable|date_format:H:i', 'personal_end' => 'nullable|date_format:H:i|required_with:personal_start', 'study_daily_limit' => 'nullable|integer|min:15|max:900', 'personal_daily_limit' => 'nullable|integer|min:15|max:900', 'event_remind_minutes' => 'sometimes|integer|min:0|max:1440', 'notification_channels' => 'sometimes|array:reminders,deadlines,calendar,focus,planning,review,updates,system', 'notification_channels.*' => 'array:enabled,push', 'notification_channels.*.enabled' => 'sometimes|boolean', 'notification_channels.*.push' => 'sometimes|boolean'] + self::todayLayoutRules());
        UserSetting::firstOrCreate(['user_id' => $request->user()->id], ['preferences' => []]);
        $prefs = DB::transaction(function () use ($request, $data) {
            // The previous zone is read AFTER the per-user lock, so two concurrent saves cannot both recompute from the same stale zone.
            User::lockForOrdering($request->user()->id);
            $record = UserSetting::where('user_id', $request->user()->id)->firstOrFail();
            $prefs = array_replace($record->preferences, $data);
            if (($prefs['work_end'] ?? '17:00') <= ($prefs['work_start'] ?? '09:00')) {
                throw ValidationException::withMessages(['work_end' => ['Work end must follow work start.']]);
            }
            if (($prefs['ramadan_work_end'] ?? '15:00') <= ($prefs['ramadan_work_start'] ?? '10:00')) {
                throw ValidationException::withMessages(['ramadan_work_end' => ['Ramadan work end must follow Ramadan work start.']]);
            }
            // Prayer times need a place. The coordinates are kept as numbers and only ever read back by their owner.
            foreach (['prayer_lat', 'prayer_lng'] as $key) {
                if (isset($prefs[$key])) {
                    $prefs[$key] = (float) $prefs[$key];
                }
            }
            if (isset($prefs['prayer_enabled'])) {
                $prefs['prayer_enabled'] = filter_var($prefs['prayer_enabled'], FILTER_VALIDATE_BOOLEAN);
            }
            if (($prefs['prayer_enabled'] ?? false) === true && (! isset($prefs['prayer_lat']) || ! isset($prefs['prayer_lng']))) {
                throw ValidationException::withMessages(['prayer_enabled' => ['Set your coordinates before turning prayer times on.']]);
            }
            // Date-only deadlines are stored as the end of their day in the account timezone, so changing the timezone moves them to the end of the
            // SAME calendar date in the new zone (the person still means "Friday"). Timed deadlines are real instants and do not move.
            $oldTimezone = $record->preferences['timezone'] ?? 'UTC';
            if (($prefs['timezone'] ?? 'UTC') !== $oldTimezone) {
                $this->recomputeDateOnlyDeadlines($request->user()->id, $oldTimezone, $prefs['timezone']);
            }
            $record->update(['preferences' => $prefs]);

            return $prefs;
        });

        return response()->json($this->withDefaults($request->user(), $prefs));
    }

    public function overview(Request $request): JsonResponse
    {
        $uid = $request->user()->id;
        $tz = UserSetting::where('user_id', $uid)->first()?->preferences['timezone'] ?? 'UTC';
        $today = CarbonImmutable::now($tz)->startOfDay();
        $start = $today->subDays(6)->utc();
        $tasks = Task::where('user_id', $uid);
        $completed = (clone $tasks)->where('status', 'completed')->count();
        $total = (clone $tasks)->count();
        $sessions = FocusSession::where('user_id', $uid)->where('status', 'completed')->whereIn('kind', ['focus', 'manual'])->where('completed_at', '>=', $start)->get();
        $days = collect(range(0, 6))->map(function ($i) use ($today, $sessions) {
            $date = $today->subDays(6 - $i)->toDateString();

            return ['date' => $date, 'minutes' => (int) floor($sessions->filter(fn ($s) => $s->completed_at->setTimezone($today->timezone)->toDateString() === $date)->sum('elapsed_seconds') / 60)];
        });

        return response()->json(['total_tasks' => $total, 'completed_tasks' => $completed, 'completion_rate' => $total ? round($completed / $total * 100) : 0, 'overdue_tasks' => (clone $tasks)->whereNotIn('status', ['completed', 'cancelled'])->where('due_at', '<', now())->count(), 'focus_minutes' => (int) floor($sessions->sum('elapsed_seconds') / 60), 'estimated_minutes' => (clone $tasks)->sum('estimated_minutes'), 'actual_minutes' => (clone $tasks)->sum('actual_minutes'), 'days' => $days, 'today' => $today->toDateString()]);
    }

    /**
     * Raw updates on purpose: no model events, so moving the zone is never counted as a postponement, and the scheduled sessions and reminders
     * are untouched.
     */
    private function recomputeDateOnlyDeadlines(int $userId, string $from, string $to): void
    {
        // Imported date-only dues (external_tasks) were stored the same way, so they follow the zone too.
        foreach ([['tasks', 'due_all_day'], ['external_tasks', 'due_is_date']] as [$table, $flag]) {
            DB::table($table)->where('user_id', $userId)->where($flag, true)->whereNotNull('due_at')->orderBy('id')->chunkById(200, function ($rows) use ($table, $from, $to) {
                foreach ($rows as $row) {
                    $old = CarbonImmutable::parse($row->due_at, 'UTC');
                    $due = Task::endOfDay($old->setTimezone($from)->toDateString(), $to);
                    if (! $due->equalTo($old)) {
                        DB::table($table)->where('id', $row->id)->update(['due_at' => $due->format('Y-m-d H:i:s'), 'updated_at' => now()]);
                    }
                }
            });
        }
    }

    public function export(Request $request): JsonResponse
    {
        app(AuditLogger::class)->log($request->user(), 'data_exported', $request);
        $data = ['profile' => $request->user()->only('name', 'email'), 'exported_at' => now()->toIso8601String()];
        foreach (self::MODELS as $key => $model) {
            $data[$key] = $model::where('user_id', $request->user()->id)->get()->makeHidden('user_id');
        } $data['settings'] = UserSetting::where('user_id', $request->user()->id)->first()?->preferences;
        $data['focus_sessions'] = FocusSession::where('user_id', $request->user()->id)->get()->makeHidden('user_id');
        $data['event_exceptions'] = CalendarEventException::whereIn('calendar_event_id', CalendarEvent::where('user_id', $request->user()->id)->select('id'))->get();
        $data['daily_checkins'] = DailyCheckin::where('user_id', $request->user()->id)->orderBy('date')->get();
        $data['assistant_proposals'] = AssistantProposal::where('user_id', $request->user()->id)->get();
        $data['automation_rules'] = AutomationRule::where('user_id', $request->user()->id)->get();
        $data['automation_runs'] = AutomationRun::where('user_id', $request->user()->id)->latest()->limit(1000)->get();
        $data['habit_entries'] = HabitEntry::whereIn('habit_id', Habit::where('user_id', $request->user()->id)->select('id'))->get();
        $data['discovery'] = UserDiscoveryState::where('user_id', $request->user()->id)->get()->map->present()->values();

        return response()->json($data);
    }
}
