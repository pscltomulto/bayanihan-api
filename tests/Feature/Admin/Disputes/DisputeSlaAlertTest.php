<?php

use App\Jobs\AlertOverdueDisputes;
use App\Mail\OverdueDisputesDigest;
use App\Models\Dispute;
use App\Models\Task;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 17, Q20 (0007 "before production"): the hourly dispute SLA alert.
|
| Contract assumed: App\Jobs\AlertOverdueDisputes (queued; hourly, without
| overlapping, on one server). Each run finds the unresolved disputes past
| decision_due_at whose new disputes.sla_alerted_at is null, stamps
| sla_alerted_at, and sends one App\Mail\OverdueDisputesDigest (sent or
| queued) reaching every active owner and admin exactly once — never a
| moderator or an inactive staff member. The digest names each dispute by its
| task title, the dispute ulid and the decision due time in Manila
| (Y-m-d H:i); it also lists disputes still awaiting the worker's response
| past response_due_at (without stamping them). It carries no statement, no
| phone and no legal name. A rerun with nothing new sends nothing; nothing is
| decided and nothing else is written.
*/

beforeEach(function () {
    R::boot();
    Mail::fake();
    $this->travelTo(Carbon::parse('2026-11-10 04:00:00', 'UTC'));
    $this->owner = AF::staff('owner');
    $this->admin = AF::staff('admin');
    $this->moderator = AF::staff('moderator');
    $this->inactive = AF::staff('admin', active: false);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function slaDispute(string $title, array $attributes): Dispute
{
    static $n = 0;
    [$poster, $worker] = R::pair();
    $poster->forceFill(['phone' => '+63917555015'.$n++, 'legal_name' => 'Ana Marie Lopez'])->save();
    $task = W::proofSubmitted($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['title' => $title]);

    return R::disputeRow(Task::query()->findOrFail($task->id), $attributes);
}

function slaRun(): void
{
    app()->call([new AlertOverdueDisputes, 'handle']);
}

/**
 * @return Collection<int, OverdueDisputesDigest>
 */
function slaDigests(): Collection
{
    return Mail::sent(OverdueDisputesDigest::class)->merge(Mail::queued(OverdueDisputesDigest::class))->values();
}

function slaTo(string $email): int
{
    return slaDigests()->filter(fn (OverdueDisputesDigest $mail) => $mail->hasTo($email))->count();
}

it('mails one digest to every active owner and admin for a dispute past its decision due time, and stamps it', function () {
    $dispute = slaDispute('Linis ng bakuran sa Bantayan', ['status' => 'open', 'statement_worker' => 'Tapos na po lahat.', 'decision_due_at' => '2026-11-09 02:00:00']);

    slaRun();

    expect(slaTo($this->owner->email))->toBe(1)
        ->and(slaTo($this->admin->email))->toBe(1)
        ->and(slaTo($this->moderator->email))->toBe(0)
        ->and(slaTo($this->inactive->email))->toBe(0)
        ->and(DB::table('disputes')->where('id', $dispute->id)->value('sla_alerted_at'))->not->toBeNull();
});

it('names the task title, the dispute ulid and the Manila due time, and nothing private', function () {
    $dispute = slaDispute('Linis ng bakuran sa Bantayan', ['status' => 'open', 'statement_worker' => 'Tapos na po lahat.', 'decision_due_at' => '2026-11-09 02:00:00']);

    slaRun();

    $body = slaDigests()->first()->render();
    expect($body)->toContain('Linis ng bakuran sa Bantayan')
        ->toContain($dispute->ulid)
        ->toContain('2026-11-09 10:00')
        ->not->toContain(R::STATEMENT)
        ->not->toContain('Tapos na po lahat.')
        ->not->toContain('+63917555015')
        ->not->toContain('Ana Marie Lopez');
});

it('alerts once per dispute: a rerun sends nothing, a newly overdue dispute gets its own digest', function () {
    $first = slaDispute('Unang gawain', ['status' => 'open', 'decision_due_at' => '2026-11-09 02:00:00']);
    slaRun();
    $sent = slaDigests()->count();

    slaRun();
    expect(slaDigests()->count())->toBe($sent);

    $second = slaDispute('Ikalawang gawain', ['status' => 'open', 'decision_due_at' => '2026-11-10 03:00:00']);
    slaRun();

    $latest = slaDigests()->slice($sent)->values();
    expect($latest)->not->toBeEmpty()
        ->and($latest->first()->render())->toContain($second->ulid)->not->toContain($first->ulid)
        ->and(slaTo($this->owner->email))->toBe(2);
});

it('skips resolved disputes and disputes not yet due, sending no mail when nothing is overdue', function () {
    $resolved = slaDispute('Tapos na', ['status' => 'resolved', 'outcome' => 'release_worker', 'resolved_at' => now(), 'decision_due_at' => '2026-11-08 02:00:00']);
    $notDue = slaDispute('Hindi pa', ['status' => 'open', 'decision_due_at' => '2026-11-11 02:00:00']);

    slaRun();

    expect(slaDigests())->toHaveCount(0)
        ->and(DB::table('disputes')->whereIn('id', [$resolved->id, $notDue->id])->whereNotNull('sla_alerted_at')->count())->toBe(0);
});

it('lists a dispute still awaiting the worker past its response time, without stamping it', function () {
    slaDispute('Lampas na ang desisyon', ['status' => 'open', 'decision_due_at' => '2026-11-09 02:00:00']);
    $awaiting = slaDispute('Walang sagot ang worker', ['status' => 'awaiting_response', 'response_due_at' => '2026-11-10 01:00:00', 'decision_due_at' => '2026-11-12 01:00:00']);

    slaRun();

    expect(slaDigests()->first()->render())->toContain($awaiting->ulid)->toContain('Walang sagot ang worker')
        ->and(DB::table('disputes')->where('id', $awaiting->id)->value('sla_alerted_at'))->toBeNull();
});

it('decides nothing and writes no admin log', function () {
    $dispute = slaDispute('Unang gawain', ['status' => 'open', 'decision_due_at' => '2026-11-09 02:00:00']);
    $before = AF::state();

    slaRun();

    expect(AF::state())->toBe($before)
        ->and($dispute->fresh()->status->value)->toBe('open');
});

it('is a queued job scheduled hourly, without overlapping, on one server', function () {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => $e->description === AlertOverdueDisputes::class);

    expect(is_subclass_of(AlertOverdueDisputes::class, ShouldQueue::class))->toBeTrue()
        ->and($event)->not->toBeNull('AlertOverdueDisputes is not scheduled');
    expect($event->expression)->toBe('0 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});

it('queues one mail per recipient, each a job of its own with retries', function () {
    slaDispute('Unang gawain', ['status' => 'open', 'decision_due_at' => '2026-11-09 02:00:00']);

    slaRun();

    Mail::assertNothingSent();
    Mail::assertQueued(OverdueDisputesDigest::class, 2);
    Mail::assertQueued(OverdueDisputesDigest::class, fn (OverdueDisputesDigest $mail) => count($mail->to) === 1 && $mail->tries > 1);
});

it('keeps delivering to the other recipients when one transport send fails, and the failed one succeeds on retry', function () {
    $manager = new MailManager(app());
    Mail::swap($manager);
    app()->instance('mail.manager', $manager);
    $transport = new class extends AbstractTransport
    {
        /** @var list<string> */
        public array $failFor = [];

        /** @var list<string> */
        public array $delivered = [];

        protected function doSend(SentMessage $message): void
        {
            $to = $message->getEnvelope()->getRecipients()[0]->getAddress();

            if (in_array($to, $this->failFor, true)) {
                throw new TransportException("Mailbox for {$to} unreachable.");
            }

            $this->delivered[] = $to;
        }

        public function __toString(): string
        {
            return 'flaky://';
        }
    };
    $manager->extend('flaky', fn () => $transport);
    config(['mail.mailers.flaky' => ['transport' => 'flaky'], 'mail.default' => 'flaky']);
    Queue::fake();
    $transport->failFor = [$this->owner->email];
    $dispute = slaDispute('Unang gawain', ['status' => 'open', 'decision_due_at' => '2026-11-09 02:00:00']);

    slaRun();

    $jobs = Queue::pushed(SendQueuedMailable::class)->values();
    expect($jobs)->toHaveCount(2)
        ->and(DB::table('disputes')->where('id', $dispute->id)->value('sla_alerted_at'))->not->toBeNull();

    $failed = [];
    foreach ($jobs as $job) {
        try {
            app()->call([$job, 'handle']);
        } catch (TransportException) {
            $failed[] = $job;
        }
    }

    expect($transport->delivered)->toBe([$this->admin->email])
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->tries)->toBeGreaterThan(1);

    $transport->failFor = [];
    app()->call([$failed[0], 'handle']);

    expect($transport->delivered)->toBe([$this->admin->email, $this->owner->email]);
});

it('claims nothing when no active owner or admin would receive the digest', function () {
    DB::table('admin_users')->whereIn('role', ['owner', 'admin'])->update(['active' => false]);
    $dispute = slaDispute('Unang gawain', ['status' => 'open', 'decision_due_at' => '2026-11-09 02:00:00']);

    slaRun();

    expect(slaDigests())->toHaveCount(0)
        ->and(DB::table('disputes')->where('id', $dispute->id)->value('sla_alerted_at'))->toBeNull();

    DB::table('admin_users')->where('id', $this->admin->id)->update(['active' => true]);
    slaRun();

    expect(slaTo($this->admin->email))->toBe(1)
        ->and(DB::table('disputes')->where('id', $dispute->id)->value('sla_alerted_at'))->not->toBeNull();
});

it('releases its claim when queueing a recipient\'s mail fails, so the next run alerts the dispute', function () {
    $manager = new MailManager(app());
    Mail::swap($manager);
    app()->instance('mail.manager', $manager);
    Queue::extend('unreachable', fn () => new class implements ConnectorInterface
    {
        public function connect(array $config): NullQueue
        {
            return new class extends NullQueue
            {
                public function push($job, $data = '', $queue = null)
                {
                    throw new RuntimeException('Queue unreachable.');
                }
            };
        }
    });
    config(['queue.connections.unreachable' => ['driver' => 'unreachable'], 'queue.default' => 'unreachable']);
    $dispute = slaDispute('Unang gawain', ['status' => 'open', 'decision_due_at' => '2026-11-09 02:00:00']);

    expect(fn () => slaRun())->toThrow(RuntimeException::class, 'Queue unreachable.');
    expect(DB::table('disputes')->where('id', $dispute->id)->value('sla_alerted_at'))->toBeNull();

    Queue::fake();
    $manager = new MailManager(app());
    Mail::swap($manager);
    app()->instance('mail.manager', $manager);
    slaRun();

    expect(Queue::pushed(SendQueuedMailable::class))->toHaveCount(2)
        ->and(DB::table('disputes')->where('id', $dispute->id)->value('sla_alerted_at'))->not->toBeNull();
});

function slaQueueFails(Closure $beforeThrowing): void
{
    $manager = new MailManager(app());
    Mail::swap($manager);
    app()->instance('mail.manager', $manager);
    Queue::extend('unreachable', fn () => new class($beforeThrowing) implements ConnectorInterface
    {
        public function __construct(private Closure $beforeThrowing) {}

        public function connect(array $config): NullQueue
        {
            return new class($this->beforeThrowing) extends NullQueue
            {
                public function __construct(private Closure $beforeThrowing) {}

                public function push($job, $data = '', $queue = null)
                {
                    ($this->beforeThrowing)();

                    throw new RuntimeException('Queue unreachable.');
                }
            };
        }
    });
    config(['queue.connections.unreachable' => ['driver' => 'unreachable'], 'queue.default' => 'unreachable']);
}

it('rethrows the queue error and reports the release error when releasing the claim also fails', function () {
    Exceptions::fake();
    slaQueueFails(fn () => DB::beforeExecuting(function (string $sql, array $bindings) {
        if (str_starts_with($sql, 'update `disputes` set `sla_alerted_at` = ?') && $bindings[0] === null) {
            throw new LogicException('Release failed.');
        }
    }));
    slaDispute('Unang gawain', ['status' => 'open', 'decision_due_at' => '2026-11-09 02:00:00']);

    expect(fn () => slaRun())->toThrow(RuntimeException::class, 'Queue unreachable.');
    Exceptions::assertReported(fn (LogicException $e) => $e->getMessage() === 'Release failed.');
});

it('releases only the disputes still carrying its own stamp', function () {
    $restamped = slaDispute('Unang gawain', ['status' => 'open', 'decision_due_at' => '2026-11-09 02:00:00']);
    $own = slaDispute('Ikalawang gawain', ['status' => 'open', 'decision_due_at' => '2026-11-09 03:00:00']);
    slaQueueFails(fn () => DB::table('disputes')->where('id', $restamped->id)->update(['sla_alerted_at' => '2026-11-10 04:30:00']));

    expect(fn () => slaRun())->toThrow(RuntimeException::class, 'Queue unreachable.');
    expect(DB::table('disputes')->where('id', $restamped->id)->value('sla_alerted_at'))->toBe('2026-11-10 04:30:00')
        ->and(DB::table('disputes')->where('id', $own->id)->value('sla_alerted_at'))->toBeNull();
});
