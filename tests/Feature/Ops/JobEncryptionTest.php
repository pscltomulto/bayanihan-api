<?php

use App\Jobs\SendOtpCode;
use App\Notifications\NewSignIn;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/*
| Phase 10 plan task 6 (Q7): a queued payload sits in Redis and on Horizon's
| failed-jobs page, so any queued job, notification or mailable whose
| constructor takes a string or an array (beyond model ids) is either
| ShouldBeEncrypted or on this reviewed allow-list, which names why its strings
| carry no personal data. A new queued class with a string or array parameter
| fails here until it is encrypted or reviewed.
|
| Reviewed in the 10a test pass (record the result in decision 0010):
|   NewSignIn carries the token (device) name the app sends, often the
|   owner's name ("Rosa's iPhone"), so it must be encrypted.
*/

const QUEUE_PAYLOAD_ALLOW_LIST = [
    'App\Jobs\SendFakeWebhook' => 'fake gateway refs and amounts only; refused in production',
    'App\Notifications\AccountNotice' => 'fixed title and body texts with points and a channel label',
    'App\Notifications\NewChatMessage' => 'task ulid and the public task title',
    'App\Notifications\StandingLowered' => 'a reason enum, the standing number and a task ulid',
    'App\Notifications\TaskNotice' => 'fixed texts about a task and its ulid',
];

/**
 * @return list<class-string>
 */
function queuedClasses(): array
{
    $classes = [];

    foreach (['Jobs', 'Notifications', 'Mail'] as $dir) {
        foreach (glob(app_path("{$dir}/*.php")) ?: [] as $file) {
            $class = 'App\\'.$dir.'\\'.basename($file, '.php');

            if (class_exists($class) && ! (new ReflectionClass($class))->isAbstract() && is_subclass_of($class, ShouldQueue::class)) {
                $classes[] = $class;
            }
        }
    }

    return $classes;
}

function takesTextOrArray(string $class): bool
{
    $constructor = (new ReflectionClass($class))->getConstructor();

    foreach ($constructor?->getParameters() ?? [] as $parameter) {
        $type = $parameter->getType();
        $names = match (true) {
            $type === null => ['mixed'],
            $type instanceof ReflectionNamedType => [$type->getName()],
            default => array_map(fn (ReflectionType $t) => $t instanceof ReflectionNamedType ? $t->getName() : 'mixed', $type->getTypes()),
        };

        if (array_intersect($names, ['string', 'array', 'mixed', 'iterable']) !== []) {
            return true;
        }
    }

    return false;
}

it('finds the queued classes to sweep', function () {
    expect(queuedClasses())->toContain(SendOtpCode::class, NewSignIn::class);
});

it('encrypts every queued class that carries text, unless it is on the reviewed allow-list', function () {
    $unencrypted = collect(queuedClasses())
        ->filter(fn (string $class) => takesTextOrArray($class))
        ->reject(fn (string $class) => is_subclass_of($class, ShouldBeEncrypted::class))
        ->reject(fn (string $class) => array_key_exists($class, QUEUE_PAYLOAD_ALLOW_LIST))
        ->values()
        ->all();

    expect($unencrypted)->toBe([]);
});

it('keeps the allow-list to queued classes that exist and still carry text', function () {
    foreach (array_keys(QUEUE_PAYLOAD_ALLOW_LIST) as $class) {
        expect(in_array($class, queuedClasses(), true))->toBeTrue("{$class} is not a queued class")
            ->and(takesTextOrArray($class))->toBeTrue("{$class} no longer needs the allow-list")
            ->and(is_subclass_of($class, ShouldBeEncrypted::class))->toBeFalse("{$class} is encrypted; drop it from the allow-list");
    }
});

it('encrypts the OTP job and the new sign-in notice', function (string $class) {
    expect(is_subclass_of($class, ShouldBeEncrypted::class))->toBeTrue();
})->with([SendOtpCode::class, NewSignIn::class]);
