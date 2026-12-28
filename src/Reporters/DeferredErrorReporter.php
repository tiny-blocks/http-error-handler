<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Reporters;

use TinyBlocks\Collection\Collection;
use TinyBlocks\Http\ErrorHandler\ErrorReporter;
use TinyBlocks\Http\ErrorHandler\Internal\Reporting\ContainedErrorReporter;
use TinyBlocks\Http\ErrorHandler\ReportedError;

/**
 * Reporter that keeps the errors and forwards them to another one after the client has its answer.
 *
 * <p>A reporter that reaches its provider over the network holds the answer for as long as the provider takes. This
 * one keeps each error in memory, and forwards all of them when the script ends, in the order they came. Under PHP-FPM,
 * or any server with <code>fastcgi_finish_request</code>, the answer is closed first, so the client does not wait. In
 * the others the client still waits.</p>
 *
 * <p>The worker stays busy until the last report ends. Only a shorter timeout at the provider protects the pool
 * from one that does not answer.</p>
 *
 * <p>A process that serves many requests calls {@see DeferredErrorReporter::flush()} after each answer. Without it the
 * errors stay in memory until the process ends, and leave with the scope of another request.</p>
 */
final class DeferredErrorReporter implements ErrorReporter
{
    /** @var Collection<ReportedError>|null */
    private ?Collection $errors = null;

    private function __construct(private readonly ContainedErrorReporter $reporter)
    {
    }

    /**
     * Creates a DeferredErrorReporter from the reporter that receives the errors later.
     *
     * @param ErrorReporter $reporter The reporter each error is forwarded to.
     * @return DeferredErrorReporter The reporter to register in the middleware.
     */
    public static function from(ErrorReporter $reporter): DeferredErrorReporter
    {
        return new DeferredErrorReporter(reporter: ContainedErrorReporter::from(reporter: $reporter));
    }

    /**
     * Forwards the errors kept so far, and forgets them.
     *
     * <p>It runs by itself when the script ends. A process that serves many requests calls it after each answer. It
     * closes the answer where the server can do it, so nothing written afterwards reaches the client. With no error
     * kept it does nothing. A failure thrown by the reporter goes to the PHP error log, and the remaining errors are
     * still forwarded.</p>
     */
    public function flush(): void
    {
        $errors = $this->errors;

        if (is_null($errors) || $errors->isEmpty()) {
            return;
        }

        $this->errors = Collection::createFromEmpty();

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        $errors->each(fn(ReportedError $error) => $this->reporter->report(error: $error));
    }

    public function report(ReportedError $error): void
    {
        if (is_null($this->errors)) {
            register_shutdown_function(function (): void {
                $this->flush();
                $this->errors = null;
            });
        }

        $this->errors = ($this->errors ?? Collection::createFromEmpty())->add($error);
    }
}
