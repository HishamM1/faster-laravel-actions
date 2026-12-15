<?php

namespace Lorisleiva\Actions;

use Illuminate\Console\Application as Artisan;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Lorisleiva\Actions\Concerns\AsCommand;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Decorators\DebounceJobDecorator;
use Lorisleiva\Actions\Decorators\JobDecorator;
use Lorisleiva\Actions\Decorators\UniqueJobDecorator;
use Lorisleiva\Actions\DesignPatterns\DesignPattern;
use Lorisleiva\Lody\Lody;

class ActionManager
{
    /** @var class-string<JobDecorator> */
    public static string $jobDecorator = JobDecorator::class;

    /** @var class-string<UniqueJobDecorator> */
    public static string $uniqueJobDecorator = UniqueJobDecorator::class;

    /** @var class-string<DebounceJobDecorator> */
    public static string $debounceJobDecorator = DebounceJobDecorator::class;

    /** @var DesignPattern[] */
    protected array $designPatterns = [];

    /** @var bool[] */
    protected array $extended = [];

    /** @var array<class-string, array<string, string>> */
    protected static array $usedTraits = [];

    /** @var array<string, array<class-string, bool>> */
    protected static array $shouldExtend = [];

    /** @var array<string, array<class-string, array<int, int>>> */
    protected static array $matchingDesignPatterns = [];

    protected string $designPatternsKey = '';

    protected ?array $candidateDesignPatterns = null;

    protected int $backtraceLimit = 10;

    /** @var array<int, array<class-string, int>> */
    protected static array $undecorated = [];

    public function __construct(array $designPatterns = [])
    {
        $this->setDesignPatterns($designPatterns);
    }

    /**
     * @param class-string<JobDecorator> $jobDecoratorClass
     */
    public static function useJobDecorator(string $jobDecoratorClass): void
    {
        static::$jobDecorator = $jobDecoratorClass;
    }

    /**
     * @param class-string<UniqueJobDecorator> $uniqueJobDecoratorClass
     */
    public static function useUniqueJobDecorator(string $uniqueJobDecoratorClass): void
    {
        static::$uniqueJobDecorator = $uniqueJobDecoratorClass;
    }

    /**
     * @param class-string<DebounceJobDecorator> $debounceJobDecoratorClass
     */
    public static function useDebounceJobDecorator(string $debounceJobDecoratorClass): void
    {
        static::$debounceJobDecorator = $debounceJobDecoratorClass;
    }

    public static function flush(): void
    {
        static::$usedTraits = [];
        static::$shouldExtend = [];
        static::$matchingDesignPatterns = [];
    }

    public function setBacktraceLimit(int $backtraceLimit): ActionManager
    {
        $this->backtraceLimit = $backtraceLimit;

        return $this;
    }

    public function setDesignPatterns(array $designPatterns): ActionManager
    {
        $this->designPatterns = $designPatterns;
        $this->refreshDesignPatternsKey();

        return $this;
    }

    public function getDesignPatterns(): array
    {
        return $this->designPatterns;
    }

    public function registerDesignPattern(DesignPattern $designPattern): ActionManager
    {
        $this->designPatterns[] = $designPattern;
        $this->refreshDesignPatternsKey();

        return $this;
    }

    protected function refreshDesignPatternsKey(): void
    {
        $this->designPatternsKey = implode('|', array_map(
            fn ($index, DesignPattern $designPattern) => $index . ':' . $designPattern->getTrait(),
            array_keys($this->designPatterns),
            $this->designPatterns
        ));
    }

    protected function getUsedTraits(string $class): array
    {
        return static::$usedTraits[$class] ??= class_uses_recursive($class);
    }

    protected function getDesignPatternsMatchingClass(string $class, array $usedTraits): array
    {
        $keys = static::$matchingDesignPatterns[$this->designPatternsKey][$class]
            ??= array_flip(array_keys($this->getDesignPatternsMatching($usedTraits)));

        return array_intersect_key($this->designPatterns, $keys);
    }

    public function getDesignPatternsMatching(array $usedTraits): array
    {
        $filter = function (DesignPattern $designPattern) use ($usedTraits) {
            return in_array($designPattern->getTrait(), $usedTraits);
        };

        return array_filter($this->getDesignPatterns(), $filter);
    }

    public function extend(Application $app, string $abstract): void
    {
        if ($this->isExtending($abstract)) {
            return;
        }

        if (! $this->shouldExtend($abstract)) {
            return;
        }

        $app->extend($abstract, function ($instance) {
            return $this->identifyAndDecorate($instance);
        });

        $this->extended[$abstract] = true;
    }

    public function isExtending(string $abstract): bool
    {
        return isset($this->extended[$abstract]);
    }

    public function shouldExtend(string $abstract): bool
    {
        if (isset(static::$shouldExtend[$this->designPatternsKey][$abstract])) {
            return static::$shouldExtend[$this->designPatternsKey][$abstract];
        }

        $usedTraits = $this->getUsedTraits($abstract);

        return static::$shouldExtend[$this->designPatternsKey][$abstract] = ! empty($this->getDesignPatternsMatching($usedTraits))
            || in_array(AsFake::class, $usedTraits);
    }

    public function identifyAndDecorate($instance)
    {
        $class = $instance::class;
        $usedTraits = $this->getUsedTraits($class);

        if (isset($usedTraits[AsFake::class]) && $instance::isFake()) {
            $instance = $instance::mock();
        }

        $fiber = static::currentFiberId();

        if (isset(static::$undecorated[$fiber][$class])) {
            if (--static::$undecorated[$fiber][$class] === 0) {
                unset(static::$undecorated[$fiber][$class]);

                if (static::$undecorated[$fiber] === []) {
                    unset(static::$undecorated[$fiber]);
                }
            }

            return $instance;
        }

        $this->candidateDesignPatterns = $this->getDesignPatternsMatchingClass($class, $usedTraits);

        try {
            $designPattern = $this->identifyFromBacktrace($usedTraits, $frame);
        } finally {
            $this->candidateDesignPatterns = null;
        }

        if (! $designPattern) {
            return $instance;
        }

        return $designPattern->decorate($instance, $frame);
    }

    protected static function currentFiberId(): int
    {
        $fiber = \Fiber::getCurrent();

        return $fiber === null ? 0 : spl_object_id($fiber);
    }

    public function resolveUndecorated(string $abstract): mixed
    {
        $fiber = static::currentFiberId();
        $pending = static::$undecorated[$fiber][$abstract] ?? 0;
        static::$undecorated[$fiber][$abstract] = $pending + 1;

        try {
            return app($abstract);
        } finally {
            if ($pending === 0) {
                unset(static::$undecorated[$fiber][$abstract]);

                if ((static::$undecorated[$fiber] ?? []) === []) {
                    unset(static::$undecorated[$fiber]);
                }
            } else {
                static::$undecorated[$fiber][$abstract] = $pending;
            }
        }
    }

    public function identifyFromBacktrace($usedTraits, ?BacktraceFrame &$frame = null): ?DesignPattern
    {
        $designPatterns = $this->candidateDesignPatterns ?? $this->getDesignPatternsMatching($usedTraits);

        if ($designPatterns === []) {
            return null;
        }

        $backtraceOptions = DEBUG_BACKTRACE_PROVIDE_OBJECT
            | DEBUG_BACKTRACE_IGNORE_ARGS;
        
        $ownNumberOfFrames = 2;
        $frames = array_slice(
            debug_backtrace($backtraceOptions, $ownNumberOfFrames + $this->backtraceLimit),
            $ownNumberOfFrames
        );
        foreach ($frames as $rawFrame) {
            $frame = new BacktraceFrame($rawFrame);

            /** @var DesignPattern $designPattern */
            foreach ($designPatterns as $designPattern) {
                if ($designPattern->recognizeFrame($frame)) {
                    return $designPattern;
                }
            }
        }

        return null;
    }

    public function registerRoutes(array | string $paths = 'app/Actions'): void
    {
        Lody::classes($paths)
            ->isNotAbstract()
            ->hasTrait(AsController::class)
            ->hasStaticMethod('routes')
            ->each(fn (string $classname) => $this->registerRoutesForAction($classname));
    }

    public function registerCommands(array | string $paths = 'app/Actions'): void
    {
        Lody::classes($paths)
            ->isNotAbstract()
            ->hasTrait(AsCommand::class)
            ->filter(function (string $classname): bool {
                return property_exists($classname, 'commandSignature')
                    || method_exists($classname, 'getCommandSignature');
            })
            ->each(fn (string $classname) => $this->registerCommandsForAction($classname));
    }

    public function registerRoutesForAction(string $className): void
    {
        $className::routes(app(Router::class));
    }

    public function registerCommandsForAction(string $className): void
    {
        Artisan::starting(function ($artisan) use ($className) {
            $artisan->resolve($className);
        });
    }
}
