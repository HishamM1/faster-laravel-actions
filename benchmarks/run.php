<?php

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Lorisleiva\Actions\ActionServiceProvider;
use Lorisleiva\Actions\Concerns\AsAction;
use Lorisleiva\Actions\Decorators\ControllerDecorator;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

class CheapAction
{
    use AsAction;

    public function handle(int $x): int
    {
        return $x + 1;
    }
}

class RoutedAction
{
    use AsAction;

    public function handle(): int
    {
        return 1;
    }
}

$app = Orchestra\Testbench\Foundation\Application::create(
    basePath: $root . '/vendor/orchestra/testbench-core/laravel',
    options: ['extra' => ['providers' => [ActionServiceProvider::class]]],
);
$app->instance('request', Request::create('/x'));

function bench(string $name, Closure $f, int $n = 50000): void
{
    for ($i = 0; $i < 2000; $i++) {
        $f();
    }

    $best = PHP_INT_MAX;

    for ($r = 0; $r < 5; $r++) {
        $t = hrtime(true);

        for ($i = 0; $i < $n; $i++) {
            $f();
        }

        $best = min($best, (hrtime(true) - $t) / $n);
    }

    printf("%-34s %9.0f ns/op\n", $name, $best);
}

bench('CheapAction::run(1)', fn () => CheapAction::run(1));
bench('CheapAction::make()', fn () => CheapAction::make());
bench('app(CheapAction::class)', fn () => app(CheapAction::class));
bench('new CheapAction', fn () => new CheapAction);

$route = new Route('GET', '/x', ['uses' => RoutedAction::class . '@__invoke']);
$route->bind(Request::create('/x'));
$route->setContainer($app);
$decorator = new ControllerDecorator(new RoutedAction, $route);
bench('ControllerDecorator::__invoke', fn () => $decorator->__invoke('handle'));
