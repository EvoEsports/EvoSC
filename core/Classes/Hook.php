<?php

namespace EvoSC\Classes;


use EvoSC\Controllers\HookController;
use Exception;

/**
 * Class Hook
 *
 * Hooks are responsible for all server & player-events. Events are transformed to hooks and hooks can also be called internally to pass data to other methods.
 * Register a Hook like Hook::('event_name', callback [, runOnce]). A list of all hooks will follow.
 *
 * callback can either be a method reference like [MyClass::class, 'methodToCall'] or a closure function(){}.
 *
 * Example:
 * Hook::add('PlayerConnect', [PlayerController::class, 'playerConnected']);
 * or
 * Hook::add('BeginMap', function(Map $map){
 *     ... do stuff ...
 * });
 *
 * @package EvoSC\Classes
 */
class Hook
{
    const PRIORITY_HIGHEST = 2;
    const PRIORITY_HIGH = 1;
    const PRIORITY_DEFAULT = 0;
    const PRIORITY_LOW = -1;
    const PRIORITY_LOWEST = -2;

    private bool $runOnce;
    private string $event;
    private $function;
    private int $priority;

    /**
     * Hook constructor.
     *
     * @param string $event
     * @param callable $function
     * @param bool $runOnce
     * @param int $priority
     */
    public function __construct(string $event, callable $function, bool $runOnce = false, int $priority = 0)
    {
        $this->event = $event;
        $this->runOnce = $runOnce;
        $this->priority = $priority;

        if (gettype($function) == "object") {
            $this->function = $function;
        } else {
            if (is_callable($function, false, $callableName)) {
                $this->function = $function;
            } else {
                Log::warning(sprintf('Invalid hook: %s->%s', $function[0], $function[1]), true);
            }
        }
    }

    /**
     * Execute the hook with the given arguments.
     * Warning: Calling a hook with the wrong number of arguments could result in an exception.
     *
     * @param array ...$arguments
     * @return bool
     */
    public function execute(...$arguments): bool
    {
        $returnedValue = true;

        try {
            if (gettype($this->function) == "object") {
                $func = $this->function;
                $returnedValue = $func(...$arguments);
            } else {
                if (is_callable($this->function, false, $callableName)) {
                    $returnedValue = call_user_func($this->function, ...$arguments);
                    // Log::write("Execute: " . $this->function[0] . "->" . $this->function[1] . "()", isDebug());
                } else {
                    throw new Exception("Function call invalid, must use: [ClassName, FunctionName] or Closure. " . serialize($this->function));
                }
            }
        } catch (Exception $e) {
            $message = $e->getMessage();
            if ($message != "Login unknown.") {
                Log::errorWithCause('Failed to execute hook', $e);
                Log::write(json_encode($this->function), isDebug());
            }
        } catch (\Throwable $e) {
            //TypeError, Error, ValueError, DivisionByZeroError, ...
            Log::errorWithCause('Failed to execute hook', $e);
            Log::write(json_encode($this->function), isDebug());
        }

        if ($this->runOnce) {
            HookController::removeHook($this);
        }

        return $returnedValue !== false;
    }

    /**
     * Get the triggering event associated with the hook.
     *
     * @return string
     */
    public function getEvent(): string
    {
        return $this->event;
    }

    /**
     * Get the hooks method called on execution.
     *
     * @return callable
     */
    public function getFunction()
    {
        return $this->function;
    }

    /**
     * Use Hook::add.
     * Register a hook.
     *
     * @param string $event
     * @param callable $callback
     * @param bool $runOnce
     * @param int $priority
     */
    public static function add(string $event, callable $callback, bool $runOnce = false, int $priority = 0)
    {
        try {
            HookController::add($event, $callback, $runOnce, $priority);
        } catch (Exception $e) {
            $message = sprintf('Failed to add hook %s: %s', $event, serialize($callback));
            Log::errorWithCause($message, $e);
        }
    }

    /**
     * Remove a hook
     *
     * @param string $event
     * @param callable $callback
     */
    public static function remove(string $event, callable $callback)
    {
        try
        {
            $hook = HookController::getHooks($event)->first(function($value, $key) use ($callback)
            {
                return $value->function === $callback;
            });

            if ($hook == null)
            {
                throw new Exception('Hook not found.');
            }

            HookController::removeHook($hook);
        }
        catch (Exception $e)
        {
            $message = sprintf('Hook %s not found for callback %s.', $event, serialize($callback));
            Log::errorWithCause($message, $e);
        }
    }

    /**
     * Fire all hooks for the given name and arguments.
     *
     * @param string $hookName
     * @param mixed ...$arguments
     * @return bool
     */
    public static function fire(string $hookName, ...$arguments): bool
    {
        $hooks = HookController::getHooks($hookName);

        if (!$hooks) {
            return true;
        }

        foreach ($hooks as $hook) {
            /** @var Hook $hook */
            try {
                if($hook->execute(...$arguments) === false){
                    return false;
                }
            } catch (\Throwable $e) {
                Log::errorWithCause("Hook execution failed", $e);
            }
        }

        return true;
    }

    /**
     * @return int
     */
    public function getPriority(): int
    {
        return $this->priority;
    }
}
