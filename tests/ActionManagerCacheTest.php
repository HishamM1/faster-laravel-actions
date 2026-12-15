<?php

namespace Lorisleiva\Actions\Tests;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Lorisleiva\Actions\ActionManager;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\BacktraceFrame;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsListener;
use Lorisleiva\Actions\Concerns\AsObject;
use Lorisleiva\Actions\Decorators\ControllerDecorator;
use Lorisleiva\Actions\DesignPatterns\ControllerDesignPattern;
use Lorisleiva\Actions\DesignPatterns\DesignPattern;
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
});

class ActionManagerCacheGuardedController
{
    use AsController;

    public static int $handled = 0;

    public function authorize(): bool
    {
        return false;
    }

    public function rules(): array
    {
        return ['left' => ['required']];
    }

    public function handle(): string
    {
        static::$handled++;

        return 'ran';
    }
}

it('keeps wrapping routed actions in the controller decorator after the design patterns are re-keyed', function () {
    Route::post('/action-manager-cache/guarded', ActionManagerCacheGuardedController::class);
    Route::post('/action-manager-cache/guarded-rekeyed', ActionManagerCacheGuardedController::class);
    ActionManagerCacheGuardedController::$handled = 0;
    $manager = app(ActionManager::class);

    $this->postJson('/action-manager-cache/guarded', ['left' => 1])->assertForbidden();

    $manager->setDesignPatterns(array_combine(
        array_map(fn ($index) => 'pattern' . $index, array_keys($manager->getDesignPatterns())),
        $manager->getDesignPatterns()
    ));

    $this->postJson('/action-manager-cache/guarded-rekeyed', ['left' => 1])->assertForbidden();
    expect(ActionManagerCacheGuardedController::$handled)->toBe(0);
});

class ActionManagerCacheCustomControllerDecorator extends ControllerDecorator
{
    public static int $constructed = 0;

    public function __construct($action, RoutingRoute $route)
    {
        static::$constructed++;

        parent::__construct($action, $route);
    }
}

it('builds the controller decorator through the container so it can be rebound', function () {
    ActionManagerCacheCustomControllerDecorator::$constructed = 0;
    app()->bind(ControllerDecorator::class, fn ($app, array $parameters) => new ActionManagerCacheCustomControllerDecorator(
        $parameters['action'],
        $parameters['route'],
    ));

    $this->postJson('/action-manager-cache/sum', ['left' => 2, 'right' => 3])
        ->assertOk()
        ->assertExactJson(['result' => 5, 'via' => 'controller']);

    expect(ActionManagerCacheCustomControllerDecorator::$constructed)->toBe(1);
});

class ActionManagerCacheLegacySignatureManager extends ActionManager
{
    public static int $consulted = 0;

    public function identifyFromBacktrace($usedTraits, ?BacktraceFrame &$frame = null): ?DesignPattern
    {
        static::$consulted++;

        return parent::identifyFromBacktrace($usedTraits, $frame);
    }
}

class ActionManagerCacheLegacySignatureController
{
    use AsController;

    public function authorize(): bool
    {
        return false;
    }

    public function handle(): string
    {
        return 'ran';
    }
}

it('consults a manager subclass that overrides identifyFromBacktrace with the two parameter signature', function () {
    ActionManagerCacheLegacySignatureManager::$consulted = 0;
    app()->scoped(ActionManager::class, fn () => new ActionManagerCacheLegacySignatureManager([new ControllerDesignPattern()]));
    app()->forgetScopedInstances();
    Route::post('/action-manager-cache/legacy', ActionManagerCacheLegacySignatureController::class);

    $this->postJson('/action-manager-cache/legacy')->assertForbidden();

    expect(ActionManagerCacheLegacySignatureManager::$consulted)->toBe(1);
});
