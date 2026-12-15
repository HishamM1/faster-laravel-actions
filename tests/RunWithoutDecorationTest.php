<?php

namespace Lorisleiva\Actions\Tests;

use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Fluent;
use Lorisleiva\Actions\ActionManager;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsCommand;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsListener;
use Lorisleiva\Actions\Concerns\AsObject;
use Lorisleiva\Actions\Decorators\CommandDecorator;
use Lorisleiva\Actions\Tests\Stubs\OperationRequestedEvent;
use RuntimeException;

class RunWithoutDecorationTest
{
    use AsObject;
    use AsController;

    public function handle(int $left, int $right): int
    {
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
}

class RunWithoutDecorationFiberAction
{
    use AsObject;
    use AsController;

    public static bool $suspend = false;

    public function __construct()
    {
        if (static::$suspend) {
            static::$suspend = false;
            \Fiber::suspend();
        }
    }

    public function handle(): int
    {
        return 1;
    }

    public function asController(): int
    {
        return 1;
    }
}

class RunWithoutDecorationOuterController
{
    use AsController;

    protected object $inner;

    public function __construct()
    {
        $this->inner = RunWithoutDecorationTest::make();
    }

    public function handle(): array
    {
        return [
            'constructed' => $this->inner::class,
            'made' => RunWithoutDecorationTest::make()::class,
            'ran' => RunWithoutDecorationTest::run(2, 3),
        ];
    }
}

class RunWithoutDecorationListener
{
    use AsObject;
    use AsListener;

    public static array $calls = [];

    public function asListener(OperationRequestedEvent $event): void
    {
        static::$calls[] = 'asListener';
    }

    public function handle(OperationRequestedEvent $event): int
    {
        static::$calls[] = 'handle';

        return $event->left + $event->right;
    }
}

class RunWithoutDecorationCommand
{
    use AsObject;
    use AsCommand;

    public static array $calls = [];

    public string $commandSignature = 'run-without-decoration:sum {left} {right}';

    public function asCommand(CommandDecorator $command): void
    {
        static::$calls[] = 'asCommand';

        $command->line('Sum: ' . $this->handle((int) $command->argument('left'), (int) $command->argument('right')));
    }

    public function handle(int $left, int $right): int
    {
        static::$calls[] = 'handle';

        return $left + $right;
    }
}

class RunWithoutDecorationFaked
{
    use AsObject;
    use AsController;
    use AsFake;

    public static int $constructed = 0;

    public function __construct()
    {
        static::$constructed++;
    }

    public function handle(int $left, int $right): int
    {
        return $left + $right;
    }
}

class RunWithoutDecorationFakedCaller
{
    use AsController;

    public function handle(): array
    {
        return ['result' => RunWithoutDecorationFaked::run(1, 2)];
    }
}

class RunWithoutDecorationExploding
{
    use AsObject;
    use AsController;

    public function __construct()
    {
        throw new RuntimeException('Exploded while resolving');
    }

    public function handle(): int
    {
        return 0;
    }
}

class RunWithoutDecorationNested
{
    use AsObject;
    use AsController;

    protected int $base;

    public function __construct()
    {
        $this->base = RunWithoutDecorationTest::run(1, 1);
    }

    public function handle(int $extra): int
    {
        return RunWithoutDecorationTest::run($this->base, $extra) + RunWithoutDecorationNestedLeaf::run();
    }
}

class RunWithoutDecorationNestedLeaf
{
    use AsObject;
    use AsListener;

    public function handle(): int
    {
        return 100;
    }
}

class RunWithoutDecorationEventFiringConstructor
{
    use AsObject;

    public function __construct()
    {
        Event::dispatch(new OperationRequestedEvent('addition', 1, 2));
    }

    public function handle(): int
    {
        return 1;
    }
}

beforeEach(function () {
    Route::post('/run-without-decoration/sum', RunWithoutDecorationTest::class);

    RunWithoutDecorationListener::$calls = [];
    RunWithoutDecorationCommand::$calls = [];
    RunWithoutDecorationFaked::$constructed = 0;
    RunWithoutDecorationFaked::clearFake();
});

it('still serves a routed action through its asController and jsonResponse methods', function () {
    $this->postJson('/run-without-decoration/sum', ['left' => 2, 'right' => 3])
        ->assertOk()
        ->assertExactJson(['result' => 5, 'via' => 'controller']);
});

it('returns the plain action from make and run inside a routed request', function () {
    Route::post('/run-without-decoration/outer', RunWithoutDecorationOuterController::class);

    $this->postJson('/run-without-decoration/outer')
        ->assertOk()
        ->assertExactJson([
            'constructed' => RunWithoutDecorationTest::class,
            'made' => RunWithoutDecorationTest::class,
            'ran' => 5,
        ]);
});

it('calls asListener when dispatched as a listener but handle when run from a listener closure', function () {
    Event::listen(OperationRequestedEvent::class, RunWithoutDecorationListener::class);
    Event::dispatch(new OperationRequestedEvent('addition', 1, 2));

    expect(RunWithoutDecorationListener::$calls)->toBe(['asListener']);

    RunWithoutDecorationListener::$calls = [];
    Event::forget(OperationRequestedEvent::class);
    $results = [];
    Event::listen(OperationRequestedEvent::class, function (OperationRequestedEvent $event) use (&$results) {
        $results[] = RunWithoutDecorationListener::run($event);
        $results[] = RunWithoutDecorationListener::make()::class;
    });
    Event::dispatch(new OperationRequestedEvent('addition', 1, 2));

    expect(RunWithoutDecorationListener::$calls)->toBe(['handle'])
        ->and($results)->toBe([3, RunWithoutDecorationListener::class]);
});

it('returns plain results from run and make in a routed constructor and a listener closure even with a raised backtrace limit', function () {
    app(ActionManager::class)->setBacktraceLimit(50);
    Route::post('/run-without-decoration/outer', RunWithoutDecorationOuterController::class);

    $this->postJson('/run-without-decoration/outer')
        ->assertOk()
        ->assertExactJson([
            'constructed' => RunWithoutDecorationTest::class,
            'made' => RunWithoutDecorationTest::class,
            'ran' => 5,
        ]);

    $results = [];
    Event::listen(OperationRequestedEvent::class, function (OperationRequestedEvent $event) use (&$results) {
        $results[] = RunWithoutDecorationListener::run($event);
    });
    Event::dispatch(new OperationRequestedEvent('addition', 4, 5));

    expect(RunWithoutDecorationListener::$calls)->toBe(['handle'])
        ->and($results)->toBe([9]);
});

it('runs through the command decorator as a command but calls handle directly through run', function () {
    registerCommands([
        RunWithoutDecorationCommand::class,
        new ClosureCommand('run-without-decoration:outer', function () {
            $this->line('Outer: ' . RunWithoutDecorationCommand::run(4, 5) . ' ' . RunWithoutDecorationCommand::make()::class);
        }),
    ]);

    $this->artisan('run-without-decoration:sum 2 3')
        ->expectsOutput('Sum: 5')
        ->assertSuccessful()
        ->run();

    expect(RunWithoutDecorationCommand::$calls)->toBe(['asCommand', 'handle']);

    RunWithoutDecorationCommand::$calls = [];

    $this->artisan('run-without-decoration:outer')
        ->expectsOutput('Outer: 9 ' . RunWithoutDecorationCommand::class)
        ->assertSuccessful()
        ->run();

    expect(RunWithoutDecorationCommand::$calls)->toBe(['handle']);
});

it('returns the mock result from run and make while faked and the real result once the fake is cleared', function () {
    RunWithoutDecorationFaked::mock()->shouldReceive('handle')->andReturn(42);

    expect(RunWithoutDecorationFaked::run(1, 2))->toBe(42)
        ->and(RunWithoutDecorationFaked::make())->toBe(RunWithoutDecorationFaked::mock())
        ->and(RunWithoutDecorationFaked::make()->handle(1, 2))->toBe(42);

    RunWithoutDecorationFaked::clearFake();

    expect(RunWithoutDecorationFaked::run(1, 2))->toBe(3)
        ->and(RunWithoutDecorationFaked::make())->toBeInstanceOf(RunWithoutDecorationFaked::class);
});

it('returns the mock result when a faked action is run from inside a routed request', function () {
    RunWithoutDecorationFaked::mock()->shouldReceive('handle')->with(1, 2)->andReturn(42);
    Route::post('/run-without-decoration/faked', RunWithoutDecorationFakedCaller::class);

    $this->postJson('/run-without-decoration/faked')
        ->assertOk()
        ->assertExactJson(['result' => 42]);
});

it('returns a Fluent from runIf false and runUnless true without constructing the action', function () {
    expect(RunWithoutDecorationFaked::runIf(false, 1, 2))->toBeInstanceOf(Fluent::class)
        ->and(RunWithoutDecorationFaked::runUnless(true, 1, 2))->toBeInstanceOf(Fluent::class)
        ->and(RunWithoutDecorationFaked::$constructed)->toBe(0)
        ->and(RunWithoutDecorationFaked::runIf(true, 1, 2))->toBe(3)
        ->and(RunWithoutDecorationFaked::runUnless(false, 1, 2))->toBe(3);
});

it('keeps decorating routed actions and listeners after an action throws while being resolved through run', function () {
    expect(fn () => RunWithoutDecorationExploding::run())->toThrow(RuntimeException::class, 'Exploded while resolving')
        ->and(fn () => RunWithoutDecorationExploding::make())->toThrow(RuntimeException::class, 'Exploded while resolving');

    $this->postJson('/run-without-decoration/sum', ['left' => 4, 'right' => 6])
        ->assertOk()
        ->assertExactJson(['result' => 10, 'via' => 'controller']);

    Event::listen(OperationRequestedEvent::class, RunWithoutDecorationListener::class);
    Event::dispatch(new OperationRequestedEvent('addition', 1, 2));

    expect(RunWithoutDecorationListener::$calls)->toBe(['asListener']);
});

it('returns the right result from nested run calls and still decorates routed actions afterwards', function () {
    expect(RunWithoutDecorationNested::run(3))->toBe(105);

    $this->postJson('/run-without-decoration/sum', ['left' => 7, 'right' => 8])
        ->assertOk()
        ->assertExactJson(['result' => 15, 'via' => 'controller']);
});

it('still decorates a different listener resolved by an event while a run action is being constructed', function () {
    Event::listen(OperationRequestedEvent::class, RunWithoutDecorationListener::class);

    expect(RunWithoutDecorationEventFiringConstructor::run())->toBe(1)
        ->and(RunWithoutDecorationListener::$calls)->toBe(['asListener']);
});

it('decorates a same-class route resolution that happens while make is resolving the action', function () {
    $controllers = [];
    $resolved = false;
    app()->resolving(RunWithoutDecorationTest::class, function () use (&$controllers, &$resolved) {
        if ($resolved) {
            return;
        }

        $resolved = true;

        $route = new \Illuminate\Routing\Route('POST', '/nested', ['uses' => RunWithoutDecorationTest::class . '@asController']);
        $route->setContainer(app());
        $controllers[] = $route->getController();
    });

    $made = RunWithoutDecorationTest::make();

    expect($made)->toBeInstanceOf(RunWithoutDecorationTest::class)
        ->and($controllers[0])->toBeInstanceOf(\Lorisleiva\Actions\Decorators\ControllerDecorator::class);
});

it('keeps the undecorated bypass inside the fiber that called make while another fiber resolves a route', function () {
    RunWithoutDecorationFiberAction::$suspend = true;

    $made = null;
    $maker = new \Fiber(function () use (&$made) {
        $made = RunWithoutDecorationFiberAction::make();
    });
    $maker->start();

    $route = new \Illuminate\Routing\Route('POST', '/fiber', ['uses' => RunWithoutDecorationFiberAction::class . '@asController']);
    $route->setContainer(app());
    $controller = $route->getController();

    $maker->resume();

    expect($controller)->toBeInstanceOf(\Lorisleiva\Actions\Decorators\ControllerDecorator::class)
        ->and($made)->toBeInstanceOf(RunWithoutDecorationFiberAction::class);
});
