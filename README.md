# Faster Laravel Actions

A performance fork of [lorisleiva/laravel-actions](https://github.com/lorisleiva/laravel-actions), based on upstream 2.13.0. All credit for the package goes to Loris Leiva and its contributors. The method signatures are unchanged, but a few behaviours differ, listed below.

What it changes:

- `ActionManager` caches `class_uses_recursive` in a static array, skips the backtrace when no design pattern trait matches, reads backtrace frames as arrays and checks the method name before `is_subclass_of`.
- `run()` and `make()` resolve the action without the backtrace detection.
- Class-only facts (traits used, `shouldExtend`, matching design patterns) are cached in static arrays that are shared by every `ActionManager` instance and survive Octane requests. `ActionManager::flush()` clears them.

Behaviour changes:

- Actions resolved through `run()`, `make()`, `runIf()` and `runUnless()` are never wrapped as a controller, listener or command, even when the call happens inside a route, event or command. Resolving the action through the container (`app()`, routes, listeners, commands) is detected as before, including other actions resolved while a `run()` or `make()` is in progress. Faked actions (`AsFake`) are still replaced by their mock. The bypass matches the class you call `make()` or `run()` on, so when the container binds that class to a different concrete class, the resolved instance is detected as before.
- The static caches persist across requests and across `ActionManager` instances. Call `ActionManager::flush()` to clear them, for example after changing which traits a class uses.
- A subclass of `ActionManager` that overrides `getDesignPatternsMatching` or `shouldExtend` shares these caches: the cached result of one manager (keyed by its design patterns) is reused instead of calling the override again for a class it has already seen.

## Benchmarks

Best of 5 runs of 50,000 calls after 2,000 warm-up calls, PHP 8.5.13, `opcache.enable_cli=1`, no JIT. Numbers are machine-dependent; compare the columns, not the absolute values.

| Operation | Upstream 2.13.0 | This fork | Speedup |
| --- | --- | --- | --- |
| `CheapAction::run(1)` | 21,500 ns | 2,645 ns | 8.1x |
| `CheapAction::make()` | 19,748 ns | 2,509 ns | 7.9x |
| `app(CheapAction::class)` | 17,983 ns | 6,817 ns | 2.6x |
| `new CheapAction` (for scale) | 33 ns | 30 ns | - |
| `ControllerDecorator::__invoke('handle')` | 44,232 ns | 28,963 ns | 1.5x |

Reproduce after `composer install`:

```
php -d opcache.enable_cli=1 benchmarks/run.php
```

---

Original README follows.

# ⚡️ Laravel Actions

[![Latest Version on Packagist](https://img.shields.io/packagist/v/lorisleiva/laravel-actions.svg)](https://packagist.org/packages/lorisleiva/laravel-actions)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/lorisleiva/laravel-actions/run-tests.yml?branch=main)](https://github.com/lorisleiva/laravel-actions/actions?query=workflow%3ATests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/lorisleiva/laravel-actions.svg)](https://packagist.org/packages/lorisleiva/laravel-actions)

![hero](https://user-images.githubusercontent.com/3642397/104024620-4e572400-51bb-11eb-97fc-c2692b16eaa7.png)

⚡ **Classes that take care of one specific task.**

This package introduces a new way of organising the logic of your Laravel applications by focusing on the actions your applications provide.

Instead of creating controllers, jobs, listeners and so on, it allows you to create a PHP class that handles a specific task and run that class as anything you want.

Therefore it encourages you to switch your focus from:

> "What controllers do I need?", "should I make a FormRequest for this?", "should this run asynchronously in a job instead?", etc.

to:

> "What does my application actually do?"

## Installation

```bash
composer require lorisleiva/laravel-actions
```

## Documentation

:books: Read the full documentation at [laravelactions.com](https://laravelactions.com/)

## Basic usage

Create your first action using `php artisan make:action PublishANewArticle` and define the `asX` methods when you want your action to be running as `X`. E.g. `asController`, `asJob`, `asListener` and/or `asCommand`.

``` php
class PublishANewArticle
{
    use AsAction;

    public function handle(User $author, string $title, string $body): Article
    {
        return $author->articles()->create([
            'title' => $title,
            'body' => $body,
        ]);
    }

    public function asController(Request $request): ArticleResource
    {
        $article = $this->handle(
            $request->user(),
            $request->get('title'),
            $request->get('body'),
        );

        return new ArticleResource($article);
    }

    public function asListener(NewProductReleased $event): void
    {
        $this->handle(
            $event->product->manager,
            $event->product->name . ' Released!',
            $event->product->description,
        );
    }
}
```

### As an object

Now, you can run your action as an object by using the `run` method like so:

```php
PublishANewArticle::run($author, 'My title', 'My content');
```

### As a controller

Simply register your action as an invokable controller in a routes file.

```php
Route::post('articles', PublishANewArticle::class)->middleware('auth');
```

### As a listener

Simply register your action as a listener of the `NewProductReleased` event.

```php
Event::listen(NewProductReleased::class, PublishANewArticle::class);
```

Then, the `asListener` method of your action will be called whenever the `NewProductReleased` event is dispatched.

```php
event(new NewProductReleased($manager, 'Product title', 'Product description'));
```

### And more...

On top of running your actions as objects, controllers and listeners, Laravel Actions also supports jobs, commands and even mocking your actions in tests.

📚 [Check out the full documentation to learn everything that Laravel Actions has to offer](https://laravelactions.com/).
