# Changelog

All notable changes to `notifications-for-laravel` are documented in this file. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 1.5.0 - 2026-12-16

### Changed

- The default mail throttle gives a slot back when the transport fails: a typed mail the mailer refused no longer
  counts against `rate_limit.per_recipient` / `per_context`, so its retry isn't held for a window the failure used
  up. A host throttle opts in through the new `Contracts\RefundsMailAttempts` (`refund(MailAttempt)`, asked with the
  attempt it counted); one without it keeps the count as before. Same rule as the Rust twin.

## 1.4.0 - 2026-11-15

### Added

- `reminders()->schedule($type, $to, restart: true)` starts a repeating chain again for a recipient whose chain
  already ended for the current anchor (acknowledged, `while()` false, cancelled, `times()` / `until()` reached). The
  new chain counts from reminder #1 and starts at the anchor's next slot; an open chain is kept.
- `reminders()->cancel($type, for: $recipient)` cancels only that recipient's repeating chain and the escalations it
  armed. One-off reminders are left alone.
- `reminders()->snooze($type, $recipient, until: $instant)` moves that recipient's next repeating reminder to
  `$until`; later ones follow whole intervals after it, while everyone else keeps the original slots. `level`,
  `times()` and armed escalations are untouched; past `until()` the chain ends. A recipient without an open chain is
  left alone. Refused with `InvalidReminderRuleException::invalidSnooze()` (`invalid_snooze`, en + sk) when `$until`
  is not in the future or the type has no repeating rule.
- `SnoozeRemindersAction`, `NotificationOperation::SnoozeReminders`, `NotificationReminder::isSnoozed()` and the
  `snoozed_until` column.
- Fake: `assertRemindersSnoozed()`, `assertRemindersCancelled($subject, for:)` and
  `assertReminderScheduled($subject, $type, restart:)`; `withReminders()` runs snooze for real.

### Changed

- `HasNotificationReminders` also syncs on save when only a repeating rule's `from()` attribute changed: a draft
  published later starts the chains of a rule with `->to()`, and a republish re-arms chains that had all ended.
- A snoozed chain whose anchor moves re-times to the new anchor and drops the snooze.

### Upgrade

- Publish and run the new migration, which adds a nullable `snoozed_until` column to `notification_reminders`:
  `php artisan vendor:publish --tag=notifications-migrations` and `php artisan migrate`. It is additive; only
  `snooze()` needs it.

## 1.3.0 - 2026-11-15

### Added

- Repeating reminders: `Reminder::every($interval)` (`CarbonInterval`, ISO-8601 or relative such
  as `'7 days'`) on a type rule, anchored to `->from($attribute)` or to when it was scheduled,
  with `->startingAfter($delay)` for the first one, `->times($max)` and
  `->until(CarbonInterface|Closure $end)`. Each recipient gets their own chain; every firing writes
  the chain's next row, so `fireDue()` stays a plain due-time query.
- A chain ends when its recipient acknowledges (`acknowledge(by:)`, `acknowledgedOnRead()`), when
  `while()` turns false, when the subject's reminders are cancelled, when the anchor is cleared,
  or at `times()` / `until()`. `schedule()` again only adds recipients who have no chain for the
  current anchor; `sync()` re-times open reminders when the anchor moves, and restarts ended chains
  when it moves later (`->rearm(false)` turns that off). A reminder too late to send is skipped
  and the chain continues, with no burst.
- `escalate()` on a repeating rule arms each level once per chain: a delay counts from the first
  reminder, and `escalate(3, to: …)` escalates after the 3rd unacknowledged reminder. A recipient's
  acknowledgement cancels only their own chain's escalations.
- Fake: `withReminders()` runs the reminder operations for real while recording the sends they
  fire, `fireDueReminders()`, and `assertReminded($user, $type, times:)`, `assertNotReminded()`,
  `assertEscalated()`.
- `NotificationReminder::recipient()` (`MorphTo`) and `isRepeating()`;
  `InvalidReminderRuleException::invalidRepeat()` (`invalid_repeat`, en + sk).

### Changed

- `acknowledge(by: $user)` ends only `$user`'s repeating chain. One-off reminders and send
  escalations are acknowledged subject-wide as before.
- Reminder and escalation sends now go through the manager, so `Notifications::fake()` records them
  like any other send. Production delivery is unchanged.

### Upgrade

- Publish and run the new migration, which adds a nullable `recipient` morph (following
  `notifications.key_type`) to `notification_reminders`:
  `php artisan vendor:publish --tag=notifications-migrations` and `php artisan migrate`. It is
  additive; existing reminders are unchanged.

## 1.2.0 - 2026-11-09

### Added

- One-click unsubscribe (opt-in, `notifications.mail.list_unsubscribe.enabled`): the mail of
  every non-mandatory type carries a `List-Unsubscribe` header (RFC 2369) and, over https, the
  one-click `List-Unsubscribe-Post: List-Unsubscribe=One-Click` header (RFC 8058). The link holds
  an encrypted, signed token (app key; `app.previous_keys` keep old links working; optional
  `ttl`) and answers at `<routes.prefix>/unsubscribe/{token}` without login, session or CSRF: POST
  switches the type's mail off for the recipient — the same per-type preference
  `preferences($user)->mute($type, Channel::Mail)` writes — idempotently; GET only shows a
  confirmation page (en + sk). New `Notifications::unsubscribe()` accessor (`url()`, `claim()`,
  `redeem()` → `UnsubscribeResult` with an `UnsubscribeOutcome`), `InvalidUnsubscribeTokenException`
  (403, `invalid_unsubscribe_token`) and fake asserts `assertUnsubscribed()` /
  `assertNothingUnsubscribed()`. Digests carry no header.
- Suppression list: the `SuppressionList` contract (`isSuppressed(string $address): bool`) is
  asked before every typed mail and digest, through `notifications.mail.suppression_list` or a
  container binding (default `NullSuppressionList`, which suppresses nothing). A suppressed
  address stops the mail — the delivery ends `undeliverable` / `suppressed`, a digest run
  `failed` — and `NotificationMailSuppressed` fires.
- Mail rate limit (opt-in, `notifications.mail.rate_limit.enabled`): the `ThrottlesMail` contract
  is asked right before a typed mail is sent; the default `DefaultMailThrottle` counts per
  recipient and per context with Laravel's RateLimiter (`per_recipient`, `per_context`, never
  limiting urgent types). A limited mail is deferred until the limit frees up or skipped
  (`when_limited`: `defer` | `skip`, cancelled `rate_limited`), and `NotificationMailThrottled`
  fires.
- `CancelReason::Suppressed` and `CancelReason::RateLimited`; `notifications:doctor` warns when
  unsubscribe links are not https and when the rate limit counts in a per-server cache store.

### Changed

- Behaviour change: muting the inbox for a whole category while
  `notifications.preferences.inbox_mutable` is off now throws `LockedNotificationChannelException`
  (422, `notification_channel_locked`) — through `muteCategory($category, Channel::Inbox)`, a
  `PreferencesUpdate` and `PATCH /preferences` (under `categories.<category>.inbox`) — like the
  same mute of one type. It stored an override that was then ignored. Switching it on stores
  nothing.
- Behaviour change: an escalation level's own `type:` must be registered and take the escalated
  subject (its `subject()` is the subject's class or a parent). `->escalate(type: …)` on a send
  throws `InvalidReminderRuleException` at the call, and a type rule's escalation is checked once
  the app has booted (at registration for a type added later). Such a level used to be accepted
  and die at fire time: retried, cancelled `unknown`, nobody escalated.
- Behaviour change: inbox items of escalations and reminders keep the escalation level and the
  reminder reference under `data._notifications`, as deliveries do. The API and `publicData()`
  never see it, but code reading `$item->data` raw now finds that key on those items.

### Fixed

- A digest whose job waits in the queue longer than `notifications.digest.lease` is no longer
  failed with its entries: the lease now starts when the job starts, not when the sweep queues
  it. A digest still queued after the lease is dispatched again (only one job sends). With a
  backlog of digest jobs, every waiting digest used to be lost and never retried.
- A reminder cancelled because a date edit made its time pass (`passed`) is scheduled again when
  the date moves back. Editing a date earlier and then back used to lose those reminders silently.
- `POST /inbox/{item}/acknowledge` on an item from an escalation level with its own `type:` now
  acknowledges the chain and cancels its next levels. It acknowledged the level's type, matched
  no row (`{"acknowledged": 0}`) and the chain kept escalating.
- The send itself re-reads the subject before the access check, as the docs promise for every
  hop. A soft-deleted subject (unless the type allows it) or one that changed since the caller
  loaded it got an inbox item and mail inline, while the same send through a fan-out delivered
  nothing. Now both answer `no_access`.
- A keyed (`once()`) fan-out to many recipients no longer throws before anything is queued. The
  replay check built one condition per recipient, which broke SQLite at about 1 000 recipients
  and MySQL/PostgreSQL at 32 768; it now checks in chunks of 1 000 per morph type.
- Interop never holds, folds or digests a password reset or sign-in code that matches a mapping of
  one of its ancestor classes (e.g. a vendor base class or `Notification` itself): it passes
  through untouched unless the type is urgent with no window. A second reset mail within the
  window was folded and never sent. `notifications:doctor` warns about such a mapping.
- An ad-hoc reminder on a type without a `subject()` (`remind('report.ready', …)` on any model,
  the documented example) fires, about no subject. Every fire threw and the row ended
  `cancelled/unknown` after three attempts. An anchored one now also follows its anchor when the
  model (with `HasNotificationReminders`) is saved, also when no type names the model as its
  subject.
- `remind()` with `->key()` and several offsets keeps a row per offset (a repeat call replaces
  each one). Each offset replaced the previous one, so only the last offset was ever sent.
- `remind()` or `schedule()` while the same reminder is being fired no longer leaves a second
  pending row behind: the waiting row is replaced by later calls and takes over the key once the
  fire closes. The reminder used to fire twice.
- After a host transaction that wrote a user's preferences rolled back, later writes for that user
  in the same long-running process (Octane, a queue worker) take the preference lock again. They
  ran unlocked, so two concurrent writes could lose one.
- A mapped notification whose subject is unknown (the type has a subject class, the notification
  no `subjectFrom()`) gets its own inbox item, as its mail is not de-duplicated either. Two such
  notifications within the window were merged into one item and the first disappeared.
- A mapped mail no longer folds into an earlier one that a host `NotificationSending` listener
  (registered after the package's) cancelled. The cancelled claim stayed `sending` and swallowed
  every later mail of the window; an unconfirmed claim now absorbs later mails for 60 seconds at
  most.
- `digests()->preview()` leaves out what the digest would drop: items whose subject is gone or no
  longer visible to the user, and muted types. It showed titles of records the user can no longer
  see.
- `InboxItemResource` renders escalated and reminder items with `$payload->escalated` and
  `$payload->reminder` set, so a type whose title, body or url uses them looks the same over the
  API as in the stored item and the mail. Items written by 1.1.0 and earlier render as before.
- The sweep no longer queues another mail job for a delivery whose job is still waiting in the
  queue. Under a backlog every sweep added up to 1 000 duplicate (no-op) jobs; a due delivery is
  now dispatched again only after `notifications.mail.lease`, in case its job was lost.
- An inbox id beyond the bigint range (`9999999999999999999`), `0` or one with a leading zero is
  "not found" before it reaches SQL: the API answered 500 on PostgreSQL (out of range) instead of
  404.
- Under `Notifications::fake()`, `send(Foo::class, …)` returns a `SendResult` whose `type` is the
  key, like the real send (it was the class name).
- The fake records every operation's type by key and every type-taking assertion
  (`assertMuted()`, `assertPreferenceSet()`, `assertReminderScheduled()`, `assertAcknowledged()`,
  …) accepts a key or a class, like the real operations, which store the key. `remind(Foo::class)`
  then `assertReminderScheduled($subject, 'foo.key')` failed.
- `InboxHandle::type()` (and so `markAllRead()` through it) accepts a type class as well as its
  key; a class matched nothing.
- An acknowledgement that lands while an escalation level is being sent ends the chain: the next
  level is no longer armed (it fired after the acknowledgement).
- A held trailing mail stays behind its window when the user changes quiet hours or timezone. It
  was re-timed to "now" and went out before the window closed, without the window's final count.
- A fan-out job retried by the queue (`--tries` > 1) after it delivered part of its chunk no longer
  delivers to those recipients again: a fan-out without `once()` gets an internal idempotency key
  (one receipt per recipient). They got a second item (or an inflated count) and a second mail.
- A preference write that cannot get the user's preference lock in time throws
  `PreferencesLockedException` (423, `preferences_locked`, a translated "try again" message)
  instead of Laravel's `LockTimeoutException`; `PATCH /preferences` answered 500.
- The Laravel `inbox` channel (`Notifications::inboxMessage()`) also re-reads the subject before
  the access check: a message about a soft-deleted subject, or one that changed since it was
  loaded, no longer gets an inbox item.
- A mail marked sent inside its window keeps its de-dup key without writing it back. When another
  mail had taken the key over meanwhile, that write raised a unique violation after the mail had
  gone out, and the delivered row was later failed as `unknown`.

## 1.1.0 - 2026-11-08

### Added

- `DELETE /inbox/{item}` (route `notifications.inbox.destroy`) deletes one of the user's items:
  204, or 404 for another user's item or a malformed id. A published routes file needs the line
  added by hand.
- `Notifications::fake()` gains an assertion for every recorded operation: `assertMarkedUnread()`,
  `assertUnarchived()`, `assertDeleted()`, `assertInboxMessage()`, `assertCategoryPreferenceSet()`,
  `assertPreferencesReset()`, `assertDigestSet()`, `assertQuietHoursSet()`, `assertTimezoneSet()`,
  `assertPruned()`, `assertSubjectForgotten()`, the negative `assertNothingMarkedRead()`,
  `assertNothingArchived()`, `assertNoPreferenceChanged()` and `assertNoRemindersScheduled()`, and
  the generic `assertRecorded(NotificationOperation $operation, ?Closure $where, ?int $times)` /
  `assertNotRecorded()` for the rest (digests, deliveries, reminder fires, backfills).
- `assertNotSent()` takes `to:` and `about:`, and `assertSent()` / `assertNotSent()` accept a type
  class as well as its key.
- `Traits\IsNotificationSubject`: the delete hook alone, for subjects without reminder rules. A
  deleted subject's inbox items follow `notifications.inbox.on_subject_deleted` and its pending
  ad-hoc reminders are cancelled. `HasNotificationReminders` now uses it.
- `php artisan about` lists the `Context key type` beside the other key types.
- `NotificationOperation::SubjectDeleted`, recorded for the inbox cleanup of
  `notifications.inbox.on_subject_deleted`.

### Changed

- Behaviour change: switching off a channel that cannot be switched off now throws
  `LockedNotificationChannelException` (422, code `notification_channel_locked`) instead of
  storing an override that was then ignored. That covers the inbox while
  `notifications.preferences.inbox_mutable` is off, a channel the type does not deliver on, and
  `mute($type)` on a type with no such channel. `PATCH /preferences` answers 422 under
  `channels.<type>.<channel>` where it used to answer 200. Switching such a channel on stores
  nothing.
- Behaviour change: a subject has at most one open send-level escalation chain per type.
  Repeated sends with `->escalate()` about the same subject used to arm one chain each (unless
  they shared a `once()` key), so a director could get ten escalations for one request. A pending
  chain now absorbs later sends and keeps its own recipients and due times; a send after the chain
  ended (last level fired, acknowledged or cancelled) arms a new one.
- Behaviour change: under `Notifications::fake()`, a send the real pipeline refuses up front
  throws the same exception instead of being recorded: an unknown type, a subject of the wrong
  class, data that is not plain JSON, an escalation without a subject (also bad keys, contexts and
  unstorable escalation recipients). A green test no longer hides a production exception; a test
  that relied on the fake accepting such a send now fails with the real exception.
- Behaviour change: `InboxItemResource` renders `data` as `[]` for an item whose type is no longer
  registered. It returned the raw stored data, so removing a type exposed what its `publicData()`
  hid.
- Behaviour change: `NotificationsManager` and `NotificationsFake` take no constructor arguments
  any more (they resolve the current container). Code that built either with `new` and a
  container must drop the argument, or get them from the container or `Notifications::fake()`.
- Behaviour change: `PreferencesHandle::muted($type)` is `false` for a type that sends no mail (it
  was `true`).
- Behaviour change: `NotificationPreferenceChanged` fires only when a write changed the stored
  override; a repeated mute, an unmute of an untouched type or a reset of untouched preferences
  fires nothing.
- Performance: with `notifications.inbox.recheck_on_read` on, reading the inbox reuses the
  subjects the query already loaded instead of reading each one again (10 items: 2 queries instead
  of 12).
- Performance: `InboxHandle::counts()` reads every context's label in one query instead of one
  query per context.
- Maintenance: `illuminate/container` is now a direct requirement (`^13.0`).
- Maintenance: delivery, digest and reminder claims use Eloquent's `incrementEach()` again (the
  Laravel 12 workaround is gone); `updated_at` is still stamped on every claim.

### Fixed

- Octane: `NotificationsManager` no longer keeps the container it was built with. It resolves
  every action from the current container, so a per-request binding (an action override, a
  sandboxed config) applies even when a provider used the facade during boot.
- Under `Notifications::fake()`, deleting a subject no longer archives or deletes its inbox items
  (`notifications.inbox.on_subject_deleted`). The cleanup now runs through the manager, so the fake
  records it like every other write.
- Acknowledging a subject no longer silences its later reminders' escalations. It stamped the
  pending later offsets too, so when one fired, its escalation was cancelled as acknowledged and
  the managers were never told. Only reminders that already went out are stamped now.
- Replaying a send with the same `once()` key no longer re-arms its escalation after the chain
  fired or was acknowledged: a replay that reached nobody new arms nothing, so the director is
  not told twice, or after the acknowledgement.
- A send that throws while delivering no longer leaves an escalation armed: the chain is armed
  only after delivery went through.
- A reminder or escalation delivered through a queued fan-out (more recipients than
  `notifications.fan_out.queue_above`) keeps its `ReminderReference`: `$payload->reminder` and
  the mail's reminder metadata were missing.
- A type passed as its class (`RequestAwaitingApproval::class`) is stored as its key. `mute()`,
  `set()` and `unmute()` stored the class name, which no read matched (the mute did nothing), and
  `schedule()` / `remind()` wrote reminder rows under the class name, beside the keyed ones and out
  of reach of `cancel('…')` and `acknowledge('…')`. Reminder filters (`pending()`, `all()`,
  `cancel()`, `sync()`, `acknowledge()`) accept a class too. A `PreferencesUpdate` (and
  `PATCH /preferences`) refuses a type that is not a key.
- With `notifications.inbox.recheck_on_read` on, `InboxHandle::find()` treats an item whose
  subject the reader can no longer access as not found, like the lists. So
  `POST`/`DELETE /inbox/{item}/read|archive` and `DELETE /inbox/{item}` answer 404 for it instead
  of changing it and rendering the live subject to a user who lost access.
- A mail held for quiet hours at delivery time no longer uses up a delivery attempt, so it still
  gets every transport try of `notifications.mail.max_attempts`, with the backoff starting at the
  first step.
- An ad-hoc relative reminder (`remind($type, Reminder::before(...))`) skips offsets that are
  already past, like a type rule does. They were scheduled and then fired all at once on the next
  sweep.
- Month and year reminder offsets no longer overflow: a month before 31 March is 28 February
  (it was 3 March), and a year after 29 February is 28 February.
- `notifications:sweep --only=reminders` fires only reminders and `--only=escalations` only
  escalations; either one fired both.
- Stored subjects are re-read the same way at every hop (queued fan-out, mail, digests, reminders,
  escalations, acknowledgements, `recheck_on_read`): no host global scope applies, for any model,
  as with `Model::fresh()` at send time. A scope used to apply only to subjects without
  `SoftDeletes`, so a request-bound scope (tenancy) cancelled their queued mail as `subject_gone`
  while a soft-deleting subject went through. Soft-deleted subjects are still refused unless the
  type allows them, and access is still the type's check.

## 1.0.0 - 2026-11-07

Initial public release. Requires PHP 8.4 or newer (tested on 8.4, 8.5 and 8.6) and Laravel 13, on
the roundly 2.x companions (crypto, enums, options, package-toolkit).

### Added

- Typed notifications: register types as small classes (`NotificationType`) or fluently with
  `Notifications::define()`, each with a key, category, channels, priority, mandatory and
  digestible flags, a collapse/de-dup window, a subject class with an access check, rendering
  hooks and reminder rules. `Notifications::types()` lists them, translated, for a settings UI.
- One send API — `Notifications::send()`, the fluent `Notifications::type()->…->send()` and
  `Notifications::for($subject)` — with pluggable recipients (`Recipients::users()`, `role()`,
  `members()`, `owner()`, `using()`, `merge()`), idempotency keys and large-set fan-out on the queue.
  Access is re-checked at every hop: send, queued mail, held mail, digest, reminder, escalation,
  and acknowledgement — a user who lost access cannot stop an escalation through an old item.
- An in-app inbox: one item per recipient, type, subject and context per window (count and latest
  actor), read/unread/archive/delete, "mark all read" scoped by the inbox handle's filters
  (`Notifications::inbox($user)->in($company)->markAllRead()`; `POST /inbox/read-all` takes
  `context`, `category` and `type`), per-context labels and counts, paginated and cursor queries,
  `revoke()`, events for broadcasting, and JSON resources without class names (actor, subject and
  context resources swappable through `notifications.resources.*`).
- Per-user preferences per type, category and channel, stored through options-for-laravel:
  mandatory types ignore mutes, muting stops mail only by default, defaults come from the type.
  An unknown type or category is refused (`UnknownNotificationTypeException`,
  `UnknownNotificationCategoryException`), and overrides of types or categories that are no longer
  registered are dropped on the next write. `Notifications::preferences($user)->update(new
  PreferencesUpdate(...))` applies several changes all or nothing — what `PATCH /preferences` uses,
  so a refused part answers 422 under its field and writes nothing.
- Email through Laravel's mail notifications in each recipient's locale, with leading or trailing
  de-dup within the window, minimal mail for sensitive subjects, at-most-once delivery with retries,
  and an address seam (`notifications.mail.address_resolver`, the contacts-for-laravel "verified
  only" recipe) that typed mail and digests both honour.
- Quiet hours in the user's timezone (urgent types bypass them) and daily or weekly digests of
  low-priority types at a local time, idempotent per user and period.
- Reminders relative to a date attribute (`Reminder::before('expires_at', 'P60D', 'P30D', 'P7D')`)
  that follow the date, stop on delete or a failed condition, re-arm on renewal, and escalate when
  not acknowledged; ad-hoc reminders with `Notifications::for($subject)->remind()`. An unreadable or
  non-positive escalation delay throws `InvalidReminderRuleException` where it is declared, and an
  ad-hoc reminder refuses a condition, an escalation or `acknowledgedOnRead()` (declare those on a
  type rule).
- Interop: map other packages' notification classes to your types (`notifications.interop.map`)
  so preferences, mandatory flags, de-dup, quiet hours and the inbox apply, or suppress them.
- A Laravel `inbox` channel, an opt-in JSON API (`notifications.routes.enabled`), the
  `notifications:sweep`, `prune`, `types`, `doctor`, `install` and `reminders:sync` commands, a
  record-only `Notifications::fake()` with assertions, and Pest expectations.
- English and Slovak translations.
