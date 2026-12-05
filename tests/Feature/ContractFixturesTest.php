<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Notifications\DataTransferObjects\PreferencesOverview;
use RoundlyConsulting\Notifications\DataTransferObjects\QuietHours;
use RoundlyConsulting\Notifications\Enums\Channel;
use RoundlyConsulting\Notifications\Enums\DigestFrequency;
use RoundlyConsulting\Notifications\Enums\Priority;
use RoundlyConsulting\Notifications\Facades\Notifications;
use RoundlyConsulting\Notifications\Http\Resources\InboxCountsResource;
use RoundlyConsulting\Notifications\Http\Resources\InboxItemResource;
use RoundlyConsulting\Notifications\Http\Resources\PreferencesResource;
use RoundlyConsulting\Notifications\Http\Resources\TypeResource;
use RoundlyConsulting\Notifications\NotificationPayload;
use RoundlyConsulting\Notifications\Recipients;
use RoundlyConsulting\Notifications\Reminders\Reminder;
use RoundlyConsulting\Notifications\Reminders\ReminderRule;
use RoundlyConsulting\Notifications\Support\DigestSchedule;
use RoundlyConsulting\Notifications\Support\Durations;
use RoundlyConsulting\Notifications\Support\Keys;
use RoundlyConsulting\Notifications\Support\MailRenderer;
use RoundlyConsulting\Notifications\Support\QuietHoursClock;
use RoundlyConsulting\Notifications\Support\TypeRegistry;
use RoundlyConsulting\Notifications\Support\UnsubscribeTokens;
use RoundlyConsulting\Notifications\Tests\Fixtures\App\Models\User;

/*
 * The contract fixtures the Rust twin (notifications-for-rust-laravel) copies byte-identical:
 * the package tables' SQLite schema, the frozen key digests, the time math (calendar offsets,
 * repeating slots, quiet hours, digest slots), the rendered mail lines in en and sk, the wire
 * shapes of the JSON resources and stored recipient specs, and an unsubscribe token issued
 * under a fixed key. Run with NOTIFICATIONS_WRITE_CONTRACT=1 to rewrite them.
 */

function notificationsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('NOTIFICATIONS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function notificationsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/** A type only the fixtures use, so the Rust twin can define the same one. */
function notificationsContractType(): void
{
    if (app(TypeRegistry::class)->has('golden.task_assigned')) {
        return;
    }

    Notifications::define('golden.task_assigned')
        ->category('tasks')
        ->label('Task assigned', 'When a task is assigned to you.')
        ->channels(Channel::Inbox, Channel::Mail)
        ->optIn(Channel::Mail)
        ->priority(Priority::Normal)
        ->title(static fn (NotificationPayload $payload): string => 'Task '.(string) ($payload->data['task'] ?? '?').' assigned')
        ->body(static fn (NotificationPayload $payload): ?string => isset($payload->data['note']) ? 'Note: '.(string) $payload->data['note'] : null)
        ->url(static fn (NotificationPayload $payload): ?string => 'https://app.test/tasks/'.(string) ($payload->data['task'] ?? ''))
        ->register();
}

/** @return array<string, mixed> */
function notificationsMailLines(MailMessage $message): array
{
    return [
        'subject' => $message->subject,
        'greeting' => $message->greeting,
        'intro' => $message->introLines,
        'action' => $message->actionText === null ? null : ['text' => $message->actionText, 'url' => $message->actionUrl],
        'outro' => $message->outroLines,
    ];
}

it('matches the schema contract fixture', function (): void {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture is the SQLite dump.');
    }

    $tables = [];

    foreach (['notification_deliveries', 'notification_digest_runs', 'notification_inbox_items', 'notification_receipts', 'notification_reminders'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    notificationsContract('schema.sqlite.json', notificationsContractJson($tables));
});

it('matches the keys contract fixture', function (): void {
    $user = User::query()->forceCreate(['id' => 5, 'name' => 'Ann', 'email' => 'ann@example.test']);
    $identity = $user->getMorphClass().':5';

    $sends = [];

    foreach ([
        ['task.assigned', null, null, 0],
        ['task.assigned', 'contract:7', 'board-3', 0],
        ['task.assigned', 'contract:7', 'board-3', 2],
        ['čaj.☕', 'x|y', null, 1],
    ] as [$type, $subject, $context, $level]) {
        $lane = Keys::lane($level);
        $sends[] = [
            'recipient' => $identity,
            'type' => $type,
            'subject' => $subject,
            'context' => $context,
            'level' => $level,
            'lane' => $lane,
            'collapse' => Keys::collapse($user, $type, $subject, $context, $lane),
            'dedupe' => Keys::dedupe($user, $type, $subject, $context, $lane),
        ];
    }

    notificationsContract('keys.json', notificationsContractJson([
        'sends' => $sends,
        'receipts' => array_map(static fn (string $key): array => ['key' => $key, 'digest' => Keys::receipt($key)], ['order-1', 'fanout:01J0000000000000000000000|5', 'ž']),
        'reminders' => array_map(static fn (array $row): array => ['input' => $row, 'digest' => Keys::reminder(...$row)], [
            ['contract:7', 'contract.expiring', 'expires_at:before', '-P7D'],
            ['contract:7', 'contract.expiring', 'scheduled:every', null],
            ['contract:7', 'contract.expiring', 'at:2026-05-01 09:00:00', 'to:user:5'],
        ]),
        'escalations' => array_map(static fn (int $level): array => ['parent' => 'abc', 'level' => $level, 'digest' => Keys::escalation('abc', $level)], [1, 2]),
        'digests' => array_map(static fn (string $value): array => ['value' => $value, 'digest' => Keys::digest($value)], ['user:5', 'board-3', '']),
    ]));
});

it('matches the time contract fixture', function (): void {
    config(['app.timezone' => 'Europe/Bratislava']);

    $dueAt = [];

    foreach ([
        ['2026-03-31 07:00:00', '-P1M'],
        ['2026-03-31 07:00:00', 'P1M'],
        ['2026-01-31 07:00:00', 'P1M1D'],
        ['2026-04-02 07:00:00', '-P7D'],
        ['2026-03-30 07:00:00', '-PT36H'],
        ['2026-10-26 08:00:00', '-P1DT2H'],
        ['2024-02-29 12:00:00', 'P1Y'],
        ['2026-06-01 00:00:00', 'P2W'],
        ['2026-06-01 00:00:00', 'PT0S'],
    ] as [$anchor, $offset]) {
        $dueAt[] = ['anchor' => $anchor, 'offset' => $offset, 'due' => ReminderRule::dueAt(CarbonImmutable::parse($anchor, 'UTC'), $offset)->format('Y-m-d H:i:s')];
    }

    $repeating = [];

    foreach ([
        ['P1D', null, '2026-03-20 08:00:00', '2026-03-20 08:00:00'],
        ['P1D', null, '2026-03-20 08:00:00', '2026-04-02 09:30:00'],
        ['P1M', 'P10D', '2026-01-31 10:00:00', '2026-01-31 10:00:00'],
        ['P1M', 'P10D', '2026-01-31 10:00:00', '2026-05-15 00:00:00'],
        ['PT4H', 'PT0S', '2026-03-29 00:00:00', '2026-03-29 05:00:00'],
        ['P1W', null, '2026-10-01 06:00:00', '2026-11-03 06:00:00'],
    ] as [$every, $starting, $anchor, $after]) {
        $rule = Reminder::every($every);
        if ($starting !== null) {
            $rule->startingAfter($starting);
        }
        $repeating[] = [
            'every' => $every,
            'starting_after' => $starting,
            'interval' => $rule->interval(),
            'anchor' => $anchor,
            'after' => $after,
            'next_due' => $rule->nextDue(CarbonImmutable::parse($anchor, 'UTC'), CarbonImmutable::parse($after, 'UTC'))->format('Y-m-d H:i:s'),
            'next_snoozed' => $rule->nextSnoozed(CarbonImmutable::parse($anchor, 'UTC'), CarbonImmutable::parse($after, 'UTC'))->format('Y-m-d H:i:s'),
        ];
    }

    $quiet = [];

    foreach ([
        ['2026-03-28 21:30:00', 'Europe/Bratislava', '22:00', '07:00'],
        ['2026-03-28 22:30:00', 'Europe/Bratislava', '22:00', '07:00'],
        ['2026-03-29 03:00:00', 'Europe/Bratislava', '22:00', '07:00'],
        ['2026-06-01 12:00:00', 'America/New_York', '08:00', '17:00'],
        ['2026-06-01 22:00:00', 'America/New_York', '08:00', '17:00'],
    ] as [$now, $timezone, $start, $end]) {
        $hours = new QuietHours($start, $end);
        $at = CarbonImmutable::parse($now, 'UTC');
        $quiet[] = [
            'now' => $now,
            'timezone' => $timezone,
            'start' => $start,
            'end' => $end,
            'quiet' => QuietHoursClock::isQuiet($at, $timezone, $hours),
            'after' => QuietHoursClock::after($at, $timezone, $hours)->format('Y-m-d H:i:s'),
        ];
    }

    $digests = [];

    foreach ([
        ['2026-03-28 06:00:00', 'Europe/Bratislava', 'daily', '08:00', null],
        ['2026-03-28 08:00:00', 'Europe/Bratislava', 'daily', '08:00', null],
        ['2026-03-28 08:00:00', 'Europe/Bratislava', 'daily', '02:30', null],
        ['2026-03-30 05:00:00', 'Europe/Bratislava', 'weekly', '08:00', null],
        ['2026-03-30 07:00:00', 'Europe/Bratislava', 'weekly', '08:00', null],
        ['2026-12-31 12:00:00', 'UTC', 'weekly', '09:00', null],
        ['2026-06-01 06:00:00', 'UTC', 'daily', '23:00', ['22:00', '07:00']],
    ] as [$now, $timezone, $frequency, $time, $quietHours]) {
        [$due, $period] = DigestSchedule::next(
            CarbonImmutable::parse($now, 'UTC'),
            $timezone,
            DigestFrequency::from($frequency),
            $time,
            $quietHours === null ? null : new QuietHours(...$quietHours),
        );
        $digests[] = ['now' => $now, 'timezone' => $timezone, 'frequency' => $frequency, 'time' => $time, 'quiet_hours' => $quietHours, 'due' => $due->format('Y-m-d H:i:s'), 'period' => $period];
    }

    $durations = [];

    foreach (['P1D', 'PT10M', 'P1W', 'P1Y2M3DT4H5M6S', '10 minutes', '2 days', 'PT0S', 'nope', '-P1D', 'P'] as $value) {
        $lenient = Durations::lenient($value);
        $durations[] = ['value' => $value, 'iso' => Durations::iso($value) === null ? null : Durations::toIso(Durations::iso($value)), 'lenient' => $lenient === null ? null : Durations::toIso($lenient), 'seconds' => $lenient === null ? null : Durations::seconds($lenient)];
    }

    notificationsContract('time.json', notificationsContractJson([
        'app_timezone' => 'Europe/Bratislava',
        'due_at' => $dueAt,
        'repeating' => $repeating,
        'quiet_hours' => $quiet,
        'digest_slots' => $digests,
        'durations' => $durations,
        'flush_period' => DigestSchedule::flushPeriod(CarbonImmutable::parse('2026-03-28 06:07:59', 'UTC')),
    ]));
});

it('matches the mail contract fixture', function (): void {
    notificationsContractType();
    config(['notifications.mail.preferences_url' => 'https://app.test/settings/notifications']);

    $named = User::query()->forceCreate(['id' => 5, 'name' => 'Ann', 'email' => 'ann@example.test']);
    $anonymous = User::query()->forceCreate(['id' => 6, 'name' => '  ', 'email' => 'anon@example.test']);
    $type = app(TypeRegistry::class)->get('golden.task_assigned');
    $at = CarbonImmutable::parse('2026-03-28 06:00:00', 'UTC');

    $payload = static fn (User $recipient, array $data, int $count): NotificationPayload => new NotificationPayload(
        type: 'golden.task_assigned',
        recipient: $recipient,
        subject: null,
        subjectKey: null,
        actor: null,
        context: null,
        data: $data,
        count: $count,
        firstAt: $at,
        lastAt: $at,
        channel: Channel::Mail,
    );

    $out = [];

    foreach (['en', 'sk'] as $locale) {
        App::setLocale($locale);
        $out[$locale] = [
            'single' => notificationsMailLines(MailRenderer::typed($type, $payload($named, ['task' => 'T-1', 'note' => 'Due Friday'], 1))),
            'folded' => notificationsMailLines(MailRenderer::typed($type, $payload($named, ['task' => 'T-2'], 4))),
            'anonymous' => notificationsMailLines(MailRenderer::typed($type, $payload($anonymous, ['task' => 'T-3'], 2))),
        ];
    }

    App::setLocale('en');

    notificationsContract('mail.json', notificationsContractJson($out));
});

it('matches the wire contract fixture', function (): void {
    notificationsContractType();
    CarbonImmutable::setTestNow('2026-03-28 06:00:00');

    $user = User::query()->forceCreate(['id' => 5, 'name' => 'Ann', 'email' => 'ann@example.test']);
    $actor = User::query()->forceCreate(['id' => 9, 'name' => 'Bob', 'email' => 'bob@example.test']);

    Notifications::type('golden.task_assigned')->to($user)->by($actor)->in('board-3')->with(['task' => 'T-1', 'note' => 'Due Friday'])->send();
    Notifications::type('golden.task_assigned')->to($user)->by($actor)->in('board-3')->with(['task' => 'T-1'])->send();

    $request = Request::create('/');
    $request->setUserResolver(static fn (): User => $user);
    $item = Notifications::inbox($user)->first();

    $preferences = Notifications::preferences($user)
        ->set('golden.task_assigned', Channel::Mail, true)
        ->muteCategory('security', Channel::Mail)
        ->digest(DigestFrequency::Daily, '07:30')
        ->quietHours('22:00', '07:00')
        ->timezone('Europe/Bratislava');
    $overview = $preferences->overview();
    $overview = new PreferencesOverview(
        array_values(array_filter($overview->rows, static fn ($row): bool => $row->type->key === 'golden.task_assigned')),
        $overview->digest,
        $overview->quietHours,
        $overview->timezone,
    );
    $definition = Notifications::types()->find('golden.task_assigned');

    $resources = [];

    foreach (['en', 'sk'] as $locale) {
        App::setLocale($locale);
        $resources[$locale] = [
            'inbox_item' => (new InboxItemResource($item))->resolve($request),
            'counts' => (new InboxCountsResource(Notifications::inbox($user)->counts()))->resolve($request),
            'type' => (new TypeResource($definition))->resolve($request),
            'preferences' => (new PreferencesResource($overview))->resolve($request),
        ];
    }

    App::setLocale('en');

    $stored = static fn (string $option): mixed => DB::table('options')->where('key', $option)->value('value');

    notificationsContract('wire.json', notificationsContractJson([
        'resources' => $resources,
        'stored_options' => [
            'notifications.channels' => $stored('notifications.channels'),
            'notifications.digest' => $stored('notifications.digest'),
            'notifications.quiet_hours' => $stored('notifications.quiet_hours'),
            'notifications.timezone' => $stored('notifications.timezone'),
        ],
        'recipient_specs' => [
            Recipients::users($user, $actor)->toStored(),
            Recipients::role($user, 'approver')->toStored(),
            Recipients::members($user)->toStored(),
            Recipients::owner()->toStored(),
            Recipients::owner('manager')->toStored(),
            Recipients::using('on-call', ['team' => 'ops', 'levels' => [1, 2]])->toStored(),
            Recipients::merge(Recipients::users($user), Recipients::owner())->toStored(),
        ],
    ]));

    CarbonImmutable::setTestNow();
});

it('matches the unsubscribe contract fixture', function (): void {
    CarbonImmutable::setTestNow('2026-03-28 06:00:00');
    config(['notifications.mail.list_unsubscribe.ttl' => 'P30D']);

    $user = User::query()->forceCreate(['id' => 5, 'name' => 'Ann', 'email' => 'ann@example.test']);
    $token = UnsubscribeTokens::issue($user, 'golden.task_assigned');
    $payload = Crypt::decryptString(strtr($token, '-_', '+/').str_repeat('=', (4 - strlen($token) % 4) % 4));

    $path = __DIR__.'/../Fixtures/contract/unsubscribe.json';

    // An encrypted token carries a random IV: once written, the stored one must still be readable.
    if (getenv('NOTIFICATIONS_WRITE_CONTRACT') === '1' || ! is_file($path)) {
        notificationsContract('unsubscribe.json', notificationsContractJson([
            'app_key' => config('app.key'),
            'now' => '2026-03-28 06:00:00',
            'token' => $token,
            'payload' => json_decode($payload, true),
        ]));
    }

    $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    expect($fixture['app_key'])->toBe(config('app.key'))
        ->and(json_decode($payload, true))->toBe($fixture['payload']);

    $claim = UnsubscribeTokens::read($fixture['token']);
    expect($claim->type)->toBe('golden.task_assigned')
        ->and($claim->recipient?->getKey())->toBe(5);

    CarbonImmutable::setTestNow();
});
