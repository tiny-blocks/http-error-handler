<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Reporters;

use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use TinyBlocks\Http\ErrorHandler\ErrorReporter;
use TinyBlocks\Http\ErrorHandler\Internal\Reporting\SentryPrivacy;
use TinyBlocks\Http\ErrorHandler\Internal\Reporting\SentryScope;
use TinyBlocks\Http\ErrorHandler\Internal\Reporting\SentryTags;
use TinyBlocks\Http\ErrorHandler\ReportedError;
use TinyBlocks\Http\ErrorHandler\ReportingFilter;

/**
 * Reporter that captures a handled error onto the Sentry hub the application initialized.
 *
 * <p>Two ways in. {@see SentryReporter::initializedWith()} takes the three values every error
 * tracking provider is configured with, boots the SDK, and binds the resulting hub as the current
 * one, so an application registering it writes no SDK code at all. {@see SentryReporter::from()}
 * takes a hub the application already holds, and touches no global state.</p>
 *
 * <p>In both ways, an event carries the stack frames of the exception and of its previous ones without the
 * arguments of the functions, whatever <code>zend.exception_ignore_args</code> says.</p>
 *
 * <p>When the current hub of the SDK has the same client as the hub of this reporter, the event leaves through the
 * current one, so in a worker with one SDK context for each request it carries the scope of its own request.</p>
 *
 * <p>A tag of the exception wins over one of the request, and both win over the default tags of the hub. A value that
 * is not text is sent as text, and one without a text, such as a <code>null</code> or an array, is left out.</p>
 *
 * <p>The tags <code>error_code</code>, <code>status_code</code>, <code>error_mapped</code>, and
 * <code>correlation_id</code> belong to this reporter. When it sends one of them, a tag of the application with
 * the same name is dropped, whether it comes from the exception, from the request, or from the hub.</p>
 *
 * <p>The SDK is not a dependency of this library, so an application registering this reporter
 * declares version 4 of <code>sentry/sentry</code> itself.</p>
 */
final readonly class SentryReporter implements ErrorReporter
{
    private function __construct(private HubInterface $hub, private ReportingFilter $filter)
    {
    }

    /**
     * Creates a SentryReporter from an initialized hub.
     *
     * @param HubInterface $hub The hub the application initialized, owner of the DSN and the transport.
     * @param ReportingFilter $filter The rule deciding which handled errors become events.
     * @return SentryReporter The configured reporter.
     */
    public static function from(
        HubInterface $hub,
        ReportingFilter $filter = ReportingFilter::SERVER_ERRORS
    ): SentryReporter {
        return new SentryReporter(hub: $hub, filter: $filter);
    }

    /**
     * Builds a SentryReporter with the SDK booted from the given deployment values.
     *
     * <p>Boots a client and binds its hub as the current one, so whatever the SDK captures outside
     * this reporter, a fatal error most of all, reaches the same project. That bind is global
     * state, which is why it is stated in the name instead of hidden.</p>
     *
     * <p>An empty release becomes no release, because a working tree is not a version. An empty or invalid
     * DSN leaves the SDK disabled. The empty one is for an environment with reporting switched off.</p>
     *
     * <p>The request never reaches the project. The SDK reads no body, and the request and the user
     * it gathers on its own are dropped before sending, so a password in a login body, an
     * authorization header or a query string never leaves the process. The arguments of the functions in the
     * stack frames are dropped as well, also for what the SDK captures outside this reporter.</p>
     *
     * @param string $dsn The DSN of the Sentry project, empty to leave the SDK disabled. It is trimmed.
     * @param string $release The version the deploy reports, as <code>package@version</code>.
     * @param string $environment The environment the deploy runs in.
     * @param ReportingFilter $filter The rule deciding which handled errors become events.
     * @return SentryReporter The configured reporter.
     */
    public static function initializedWith(
        string $dsn,
        string $release,
        string $environment,
        ReportingFilter $filter = ReportingFilter::SERVER_ERRORS
    ): SentryReporter {
        $client = ClientBuilder::create(options: [
            'dsn'                   => trim($dsn),
            'release'               => $release === '' ? null : $release,
            'environment'           => $environment,
            'before_send'           => SentryPrivacy::strip(...),
            'max_request_body_size' => 'never'
        ])->getClient();

        return new SentryReporter(hub: SentrySdk::setCurrentHub(hub: new Hub(client: $client)), filter: $filter);
    }

    public function report(ReportedError $error): void
    {
        if (!$this->filter->accepts(error: $error)) {
            return;
        }

        $client = $this->hub->getClient();
        $current = SentrySdk::getCurrentHub();
        $hub = !is_null($client) && $current->getClient() === $client ? $current : $this->hub;

        $hub->withScope(callback: static function (Scope $scope) use ($error, $hub): void {
            SentryScope::apply(error: $error, scope: $scope);

            $hub->captureEvent(
                event: Event::createEvent()->setTags(tags: SentryTags::of(error: $error)->toArray()),
                hint: EventHint::fromArray(hintData: ['exception' => $error->exception])
            );
        });
    }
}
