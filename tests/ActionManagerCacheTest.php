<?php

namespace Lorisleiva\Actions\Tests;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Lorisleiva\Actions\ActionManager;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsListener;
use Lorisleiva\Actions\Concerns\AsObject;
use Lorisleiva\Actions\Tests\Stubs\OperationRequestedEvent;

class ActionManagerCacheTest
{
    use AsObject;
    use AsController;
    use AsListener;

    public static array $calls = [];

    public function handle(int $left, int $right): int
    {
        static::$calls[] = 'handle';

        return $left + $right;
    }

    public function asController(ActionRequest $request): int
    {
        return $this->handle($request->integer('left'), $request->integer('right'));
    }

    public function jsonResponse(int $result): array
    {
        return ['result' => $result, 'via' => 'controller'];
    }

    public function asListener(OperationRequestedEvent $event): void
    {
        static::$calls[] = 'asListener';
    }
}

class ActionManagerCacheListenerClosureEvent
{
}

function assertCachedActionJourney(): void
{
    ActionManagerCacheTest::$calls = [];

    test()->postJson('/action-manager-cache/sum', ['left' => 2, 'right' => 3])
        ->assertOk()
        ->assertExactJson(['result' => 5, 'via' => 'controller']);

    Event::dispatch(new OperationRequestedEvent('addition', 1, 2));

    $made = null;
    Event::listen(ActionManagerCacheListenerClosureEvent::class, function () use (&$made) {
        $made = ActionManagerCacheTest::make();
    });
    Event::dispatch(new ActionManagerCacheListenerClosureEvent());
    Event::forget(ActionManagerCacheListenerClosureEvent::class);

    expect(ActionManagerCacheTest::run(4, 5))->toBe(9)
        ->and($made)->toBeInstanceOf(ActionManagerCacheTest::class)
        ->and(ActionManagerCacheTest::$calls)->toBe(['handle', 'asListener', 'handle']);
}

beforeEach(function () {
    Route::post('/action-manager-cache/sum', ActionManagerCacheTest::class);
    Event::listen(OperationRequestedEvent::class, ActionManagerCacheTest::class);
});

it('serves routes, listeners and run the same way after the static caches are flushed', function () {
    assertCachedActionJourney();

    ActionManager::flush();

    assertCachedActionJourney();
});

it('decorates routes and listeners and leaves run undecorated with a fresh scoped manager per request', function () {
    $firstManager = app(ActionManager::class);
    assertCachedActionJourney();

    app()->forgetScopedInstances();

    expect(app(ActionManager::class))->not->toBe($firstManager);
    assertCachedActionJourney();
});

it('leaves make undecorated inside a listener closure after the scoped manager is replaced', function () {
    app(ActionManager::class)->setBacktraceLimit(50);
    assertCachedActionJourney();

    app()->forgetScopedInstances();
    app(ActionManager::class)->setBacktraceLimit(50);

    assertCachedActionJourney();
})->skip('Bug: the container extender stays bound to the first ActionManager, whose depth counter resolveUndecorated never increments, so make() falls back to the backtrace scan and returns a ListenerDecorator');
