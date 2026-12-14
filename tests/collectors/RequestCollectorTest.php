<?php

declare(strict_types=1);

namespace yii\debug\tests\collectors;

use PHPForge\Debug\Helper\SensitiveDataRedactor;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use ReflectionMethod;
use stdClass;
use Xepozz\InternalMocker\MockerState;
use Yii;
use yii\base\{Action, InlineAction};
use yii\debug\collectors\RequestCollector;
use yii\debug\Module;
use yii\debug\tests\provider\RequestCollectorProvider;
use yii\debug\tests\support\{Captured, TestCase};
use yii\debug\tests\support\stub\Identity;
use yii\debug\tests\support\stub\request\{BridgeRequest, ServerRequest, UploadedFile};
use yii\helpers\Json;
use yii\web\{Controller, Session};

use function session_status;

use const PHP_SESSION_ACTIVE;
use const UPLOAD_ERR_NO_FILE;
use const UPLOAD_ERR_OK;

/**
 * Unit tests for {@see RequestCollector} covering header capture, action narrowing, censor masking, response-header
 * aggregation, flash retrieval, superglobal normalization, reads from a bound PSR-7 server request, and the
 * startup/shutdown lifecycle.
 *
 * {@see RequestCollectorProvider} for test case data providers.
 */
#[Group('collector')]
#[Group('request')]
final class RequestCollectorTest extends TestCase
{
    public function testApplyConfiguredCensorsContinuesAfterNonArrayHeaderSection(): void
    {
        $collector = $this->makeCollector();

        $collector->censoredVariableNames = ['X-Secret'];

        self::assertSame(
            [
                'requestHeaders' => 'not-an-array',
                'responseHeaders' => ['X-Secret' => '****'],
            ],
            $this->invoke(
                $collector,
                'applyConfiguredCensors',
                [
                    [
                        'requestHeaders' => 'not-an-array',
                        'responseHeaders' => ['X-Secret' => 'secret'],
                    ],
                ],
            ),
            'A non-array request-header section must not prevent response-header censorship.',
        );
    }

    public function testCaptureAppliesConfiguredCensorsToBoundPsr7RequestValues(): void
    {
        $collector = $this->makeBoundCollector(
            new ServerRequest(
                parsedBody: ['f' => 'post-marker'],
                queryParams: ['q' => 'query-marker'],
            ),
        );

        $collector->censoredVariableNames = [
            '_POST',
            'X-Secret',
        ];

        Yii::$app
            ->getResponse()
            ->getHeaders()
            ->set('X-Secret', 'response-secret');

        $saved = $this->captureData($collector);

        $responseHeaders = $saved['responseHeaders'] ?? null;

        self::assertSame(
            '****',
            $saved['POST'] ?? null,
            'Censored body parameters must be masked.',
        );
        self::assertSame(
            ['q' => 'query-marker'],
            $saved['GET'] ?? null,
            'Uncensored query parameters must remain visible.',
        );
        self::assertIsArray(
            $responseHeaders,
            'Response headers must remain an array.',
        );
        self::assertSame(
            '****',
            $responseHeaders['X-Secret'] ?? null,
            'Censored response header must be masked.',
        );
    }

    public function testCaptureAppliesTheModuleCapturePolicy(): void
    {
        $collector = $this->makeCollector();

        $module = new Module('debug');

        $module->sensitiveKeys = [...SensitiveDataRedactor::DEFAULT_KEYS, 'tenant_code'];

        $collector->module = $module;

        $GLOBALS['_GET'] = [
            'page' => '2',
            'tenant_code' => 'tenant-secret',
        ];

        self::assertSame(
            [
                'page' => '2',
                'tenant_code' => SensitiveDataRedactor::PLACEHOLDER,
            ],
            $this->captureData($collector)['GET'] ?? null,
            'Keys the module adds to its policy must be redacted.',
        );
    }

    public function testCaptureBuildsActionFromInlineAction(): void
    {
        $collector = $this->makeCollector();

        $controller = new Controller('site', Yii::$app);
        $action = new InlineAction('index', $controller, 'actionIndex');

        Yii::$app->requestedAction = $action;

        $saved = $this->captureData($collector);

        self::assertSame(
            $controller::class . '::actionIndex()',
            $saved['action'] ?? null,
            'Inline actions must use controller-method notation.',
        );
        self::assertSame(
            'site/index',
            $saved['route'] ?? null,
            'Route must echo the action unique id.',
        );
    }

    public function testCaptureBuildsActionFromRegularAction(): void
    {
        $collector = $this->makeCollector();

        $controller = new Controller('site', Yii::$app);

        $action = new class ('run', $controller) extends Action {
            public function run(): void {}
        };

        Yii::$app->requestedAction = $action;

        $saved = $this->captureData($collector);

        self::assertSame(
            $action::class . '::run()',
            $saved['action'] ?? null,
            'Standalone actions must use class-run notation.',
        );
    }

    public function testCaptureCapturesRequestBodyWhenNonEmpty(): void
    {
        $collector = $this->makeCollector();

        $request = Yii::$app->getRequest();

        $request->setRawBody('{"k":"v"}');
        $request->setBodyParams(['k' => 'v']);
        $request->getHeaders()->set('Content-Type', 'application/json');

        $saved = $this->captureData($collector);

        self::assertSame(
            [
                'Content Type' => 'application/json',
                'Decoded' => ['k' => 'v'],
                'Raw' => '{"k":"v"}',
            ],
            $saved['requestBody'] ?? null,
            'Request body must retain the exact decoded and raw payload.',
        );
        self::assertSame(
            [
                'isAjax' => false,
                'isFlash' => false,
                'isPjax' => false,
                'isSecureConnection' => false,
                'method' => 'GET',
            ],
            $saved['general'] ?? null,
            'General request metadata must retain its complete shape.',
        );
    }

    public function testCaptureCensorsRequestHeadersListedInCensoredVariableNames(): void
    {
        $collector = $this->makeCollector();

        $collector->censoredVariableNames = ['authorization'];

        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->set('Authorization', 'Bearer secret');
        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->set('X-Public', 'visible');

        $saved = $this->captureData($collector);

        $requestHeaders = $saved['requestHeaders'] ?? null;

        self::assertIsArray(
            $requestHeaders,
            "'requestHeaders' slot must be an array.",
        );
        self::assertSame(
            '****',
            $requestHeaders['authorization'] ?? null,
            'Censored request header must be masked.',
        );
        self::assertSame(
            'visible',
            $requestHeaders['x-public'] ?? null,
            'Unlisted request headers must remain visible.',
        );
    }

    #[DataProviderExternal(RequestCollectorProvider::class, 'nonArrayParsedBodies')]
    public function testCaptureCollapsesNonArrayParsedBodyToEmptyPost(object|null $parsedBody): void
    {
        $collector = $this->makeBoundCollector(new ServerRequest(parsedBody: $parsedBody));

        $GLOBALS['_POST'] = ['stale' => 'post'];

        self::assertSame(
            [],
            $this->captureData($collector)['POST'] ?? null,
            "Non-array parsed body must yield '[]'.",
        );
    }

    public function testCaptureCollapsesSingleValueHeaderArrayToScalar(): void
    {
        $collector = $this->makeCollector();

        Yii::$app->getRequest()->getHeaders()->set('X-Single', 'only');

        $saved = $this->captureData($collector);

        $requestHeaders = $saved['requestHeaders'] ?? null;

        self::assertIsArray(
            $requestHeaders,
            "'requestHeaders' slot must be an array.",
        );
        self::assertSame(
            'only',
            $requestHeaders['x-single'] ?? null,
            'Single-value header must collapse to the scalar value.',
        );
    }

    public function testCaptureDescribesUploadedFileLeavesWithoutAccessorsAsNull(): void
    {
        $collector = $this->makeBoundCollector(
            new ServerRequest(
                uploadedFiles: [
                    'broken' => 'not-a-file',
                    'opaque' => new stdClass(),
                    'scalar' => 42,
                ],
            ),
        );

        $unknown = [
            'name' => null,
            'type' => null,
            'error' => null,
            'size' => null,
        ];

        self::assertSame(
            [
                'broken' => $unknown,
                'opaque' => $unknown,
                'scalar' => $unknown,
            ],
            $this->captureData($collector)['FILES'] ?? null,
            "Every attribute a leaf does not provide must be 'null'.",
        );
    }

    public function testCaptureKeepsArgvThatDoesNotRepeatTheQueryString(): void
    {
        $collector = $this->makeCollector();

        $GLOBALS['_SERVER'] = [
            'QUERY_STRING' => 'token=query-secret',
            'argc' => 2,
            'argv' => ['vendor/bin/worker', '--token=worker-option'],
        ];

        $server = $this->captureData($collector)['SERVER'] ?? null;

        self::assertIsArray(
            $server,
            'Server variables must remain an array.',
        );
        self::assertSame(
            ['vendor/bin/worker', '--token=worker-option'],
            $server['argv'] ?? null,
            'An argv list of the process must stay as PHP passed it.',
        );
        self::assertSame(
            2,
            $server['argc'] ?? null,
            'The argument count of the process must stay unchanged.',
        );
    }

    public function testCaptureKeepsMultiValueHeaderAsArray(): void
    {
        $collector = $this->makeCollector();

        $request = Yii::$app->getRequest();

        $request
            ->getHeaders()
            ->add('X-Multi', 'a')
            ->add('X-Multi', 'b');

        $saved = $this->captureData($collector);

        $requestHeaders = $saved['requestHeaders'] ?? null;

        self::assertIsArray(
            $requestHeaders,
            "'requestHeaders' slot must be an array.",
        );
        self::assertSame(
            [
                'a',
                'b',
            ],
            $requestHeaders['x-multi'] ?? null,
            'Multi-value header must stay as a list.',
        );
    }

    /**
     * @param array<string, mixed> $request Request component configuration.
     */
    #[DataProviderExternal(RequestCollectorProvider::class, 'unboundRequests')]
    public function testCaptureKeepsSuperglobalSourcesWithoutBoundPsr7Request(array $request): void
    {
        $collector = $this->makeCollector(['request' => $request]);

        MockerState::addCondition(
            'yii\\debug\\collectors',
            'headers_list',
            [],
            ['X-Classic: header-marker'],
        );

        Yii::$app->getResponse()->getHeaders()->set('X-Yii', 'response-marker');

        $files = [
            'doc' => [
                'name' => 'a.txt',
                'type' => 'text/plain',
                'tmp_name' => '/tmp/php-upload',
                'error' => UPLOAD_ERR_OK,
                'size' => 5,
            ],
        ];

        $GLOBALS['_FILES'] = $files;
        $GLOBALS['_GET'] = ['q' => 'query-marker'];
        $GLOBALS['_POST'] = ['f' => 'post-marker'];
        $GLOBALS['_SERVER'] = ['SERVER_MARKER' => 'server-marker'];

        $saved = $this->captureData($collector);

        self::assertSame(
            $files,
            $saved['FILES'] ?? null,
            'Uploads must come from the superglobal.',
        );
        self::assertSame(
            ['q' => 'query-marker'],
            $saved['GET'] ?? null,
            'Query parameters must come from the superglobal.',
        );
        self::assertSame(
            ['f' => 'post-marker'],
            $saved['POST'] ?? null,
            'Body parameters must come from the superglobal.',
        );
        self::assertSame(
            ['SERVER_MARKER' => 'server-marker'],
            $saved['SERVER'] ?? null,
            'Server variables must come from the superglobal.',
        );
        self::assertSame(
            ['X-Classic' => 'header-marker'],
            $saved['responseHeaders'] ?? null,
            "Response headers must come from 'headers_list()'.",
        );
    }

    public function testCaptureLeavesActionAsNullWhenNoRequestedAction(): void
    {
        $collector = $this->makeCollector();

        Yii::$app->requestedAction = null;
        Yii::$app->requestedRoute = 'site/default';

        $saved = $this->captureData($collector);

        self::assertArrayHasKey(
            'action',
            $saved,
            "Action slot must be present even when 'null'.",
        );
        self::assertNull(
            $saved['action'],
            "Missing requested action must yield 'null'.",
        );
        self::assertSame(
            'site/default',
            $saved['route'] ?? null,
            'Route must fall back to requestedRoute.',
        );
    }

    public function testCaptureLeavesRequestBodyEmptyWhenRawBodyIsEmpty(): void
    {
        $collector = $this->makeCollector();

        Yii::$app->getRequest()->setRawBody('');

        $saved = $this->captureData($collector);

        self::assertSame(
            [],
            $saved['requestBody'] ?? null,
            "Empty raw body must collapse to '[]'.",
        );
    }

    public function testCaptureReadsGlobalsForVariablesTheBoundRequestDoesNotProvide(): void
    {
        $collector = $this->makeBoundCollector(new stdClass());

        $collector->displayVars = ['_FILES', '_GET', '_POST', '_SERVER'];

        $GLOBALS['_FILES'] = ['doc' => ['name' => 'a.txt']];
        $GLOBALS['_GET'] = ['q' => 'query-marker'];
        $GLOBALS['_POST'] = ['f' => 'post-marker'];
        $GLOBALS['_SERVER'] = ['SERVER_MARKER' => 'server-marker'];

        $saved = $this->captureData($collector);

        self::assertSame(
            ['doc' => ['name' => 'a.txt']],
            $saved['FILES'] ?? null,
            'Uploads must fall back to the superglobal.',
        );
        self::assertSame(
            ['q' => 'query-marker'],
            $saved['GET'] ?? null,
            'Query parameters must fall back to the superglobal.',
        );
        self::assertSame(
            ['f' => 'post-marker'],
            $saved['POST'] ?? null,
            'Body parameters must fall back to the superglobal.',
        );
        self::assertSame(
            ['SERVER_MARKER' => 'server-marker'],
            $saved['SERVER'] ?? null,
            'Server variables must fall back to the superglobal.',
        );
    }

    public function testCaptureReadsRequestVariablesFromBoundPsr7Request(): void
    {
        $collector = $this->makeBoundCollector(
            new ServerRequest(
                cookieParams: ['theme' => 'dark'],
                parsedBody: ['f' => 'post-marker'],
                queryParams: ['q' => 'query-marker'],
                serverParams: ['SERVER_MARKER' => 'request-server'],
            ),
        );

        $collector->displayVars = ['_FILES', '_GET', '_POST', '_SERVER', '_SESSION', '_UNDEFINED'];

        $GLOBALS['_FILES'] = ['stale' => ['name' => 'stale.txt']];
        $GLOBALS['_GET'] = ['stale' => 'query'];
        $GLOBALS['_POST'] = ['stale' => 'post'];
        $GLOBALS['_SERVER'] = ['SERVER_MARKER' => 'process-server'];

        $_SESSION = ['marker' => 'session-marker'];

        $saved = $this->captureData($collector);

        $_SESSION = [];

        self::assertSame(
            [],
            $saved['FILES'] ?? null,
            'Uploads must come from the bound request.',
        );
        self::assertSame(
            ['q' => 'query-marker'],
            $saved['GET'] ?? null,
            'Query parameters must come from the bound request.',
        );
        self::assertSame(
            ['f' => 'post-marker'],
            $saved['POST'] ?? null,
            'Body parameters must come from the parsed body.',
        );
        self::assertSame(
            ['SERVER_MARKER' => 'request-server'],
            $saved['SERVER'] ?? null,
            'Server variables must come from the bound request.',
        );
        self::assertSame(
            ['marker' => 'session-marker'],
            $saved['SESSION'] ?? null,
            'Session data must still come from the superglobal.',
        );
        self::assertSame(
            [],
            $saved['UNDEFINED'] ?? null,
            "A variable missing from both sources must yield '[]'.",
        );
    }

    public function testCaptureReadsResponseHeadersFromYiiResponseWhenPsr7RequestIsBound(): void
    {
        $collector = $this->makeBoundCollector(new ServerRequest());

        MockerState::addCondition(
            'yii\\debug\\collectors',
            'headers_list',
            [],
            ['X-Classic: header-marker'],
        );

        $headers = Yii::$app->getResponse()->getHeaders();

        $headers->set('x-lab-marker', 'one');
        $headers->add('X-Multi', 'a');
        $headers->add('X-Multi', 'b');

        self::assertSame(
            [
                'X-Lab-Marker' => 'one',
                'X-Multi' => [
                    'a',
                    'b',
                ],
            ],
            $this->captureData($collector)['responseHeaders'] ?? null,
            'Headers must come from the Yii response, named as Yii sends them.',
        );
    }

    public function testCaptureReadsUploadedFilesInFilesLayoutFromBoundPsr7Request(): void
    {
        $collector = $this->makeBoundCollector(
            new ServerRequest(
                uploadedFiles: [
                    'single' => new UploadedFile('a.txt', 'text/plain', UPLOAD_ERR_OK, 5),
                    'docs' => [
                        new UploadedFile('b.txt', 'text/plain', UPLOAD_ERR_OK, 3),
                        new UploadedFile('c.txt', 'text/plain', UPLOAD_ERR_OK, 4),
                    ],
                    'form' => [
                        'avatar' => new UploadedFile('d.png', 'image/png', UPLOAD_ERR_OK, 3),
                        'missing' => new UploadedFile(null, null, UPLOAD_ERR_NO_FILE, null),
                    ],
                ],
            ),
        );

        self::assertSame(
            [
                'single' => [
                    'name' => 'a.txt',
                    'type' => 'text/plain',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 5,
                ],
                'docs' => [
                    'name' => [
                        'b.txt',
                        'c.txt',
                    ],
                    'type' => [
                        'text/plain',
                        'text/plain',
                    ],
                    'error' => [
                        UPLOAD_ERR_OK,
                        UPLOAD_ERR_OK,
                    ],
                    'size' => [
                        3,
                        4,
                    ],
                ],
                'form' => [
                    'name' => [
                        'avatar' => 'd.png',
                        'missing' => null,
                    ],
                    'type' => [
                        'avatar' => 'image/png',
                        'missing' => null,
                    ],
                    'error' => [
                        'avatar' => UPLOAD_ERR_OK,
                        'missing' => UPLOAD_ERR_NO_FILE,
                    ],
                    'size' => [
                        'avatar' => 3,
                        'missing' => null,
                    ],
                ],
            ],
            $this->captureData($collector)['FILES'] ?? null,
            'Nested uploads must keep the attribute-first layout PHP uses.',
        );
    }

    public function testCaptureRebuildsArgvFromTheRedactedQueryString(): void
    {
        $collector = $this->makeCollector();

        $GLOBALS['_SERVER'] = [
            'QUERY_STRING' => 'token=query+secret&page=1',
            'argc' => 2,
            'argv' => ['token=query', 'secret&page=1'],
        ];

        $server = $this->captureData($collector)['SERVER'] ?? null;

        self::assertIsArray(
            $server,
            'Server variables must remain an array.',
        );
        self::assertSame(
            ['token=%5Bredacted%5D&page=1'],
            $server['argv'] ?? null,
            'The argv split of the query string must be rebuilt from its redacted form.',
        );
        self::assertSame(
            1,
            $server['argc'] ?? null,
            'The argument count must follow the rebuilt list.',
        );
    }

    public function testCaptureRedactsConfiguredCsrfAndAuthKeyNamesWithoutLoadingTheUserComponent(): void
    {
        $collector = $this->makeCollector(
            [
                'request' => [
                    'csrfHeader' => 'X-Form-Guard',
                    'csrfParam' => '_guard',
                ],
                'user' => [
                    'authKeyParam' => '__guardKey',
                    'identityClass' => Identity::class,
                ],
            ],
        );

        $request = Yii::$app->getRequest();

        $request
            ->getHeaders()
            ->set('X-Form-Guard', 'header-secret');
        $request->setRawBody('_guard=form-secret&title=visible');
        $request->setBodyParams(
            [
                '_guard' => 'form-secret',
                'title' => 'visible',
            ],
        );

        $GLOBALS['_POST'] = [
            '_guard' => 'form-secret',
            'title' => 'visible',
        ];
        $GLOBALS['_SERVER'] = ['HTTP_X_FORM_GUARD' => 'header-secret'];
        $GLOBALS['_SESSION'] = [
            '__authKey' => 'unrelated-value',
            '__guardKey' => 'auth-secret',
            '__id' => 7,
            '_guard' => 'session-secret',
        ];

        try {
            $saved = $this->captureData($collector);
        } finally {
            unset($GLOBALS['_SESSION']);
        }

        self::assertFalse(
            Yii::$app->has('user', true),
            'The capture must not instantiate the user component.',
        );
        self::assertNotSame(
            PHP_SESSION_ACTIVE,
            session_status(),
            'The capture must not open the session.',
        );
        self::assertSame(
            [
                '__authKey' => 'unrelated-value',
                '__guardKey' => SensitiveDataRedactor::PLACEHOLDER,
                '__id' => 7,
                '_guard' => SensitiveDataRedactor::PLACEHOLDER,
            ],
            $saved['SESSION'] ?? null,
            'The configured auth-key and CSRF session names must be redacted.',
        );
        self::assertSame(
            [
                '_guard' => SensitiveDataRedactor::PLACEHOLDER,
                'title' => 'visible',
            ],
            $saved['POST'] ?? null,
            'The configured CSRF form field must be redacted.',
        );
        self::assertSame(
            ['HTTP_X_FORM_GUARD' => SensitiveDataRedactor::PLACEHOLDER],
            $saved['SERVER'] ?? null,
            'The server alias of the configured CSRF header must be redacted.',
        );

        $requestBody = $saved['requestBody'] ?? null;
        $requestHeaders = $saved['requestHeaders'] ?? null;

        self::assertIsArray(
            $requestBody,
            'Request body must remain an array.',
        );
        self::assertIsArray(
            $requestHeaders,
            'Request headers must remain an array.',
        );
        self::assertSame(
            [
                '_guard' => SensitiveDataRedactor::PLACEHOLDER,
                'title' => 'visible',
            ],
            $requestBody['Decoded'] ?? null,
            'The configured CSRF field must be redacted in the decoded body.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $requestBody['Raw'] ?? null,
            'The raw body repeating the CSRF field must be suppressed.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $requestHeaders['x-form-guard'] ?? null,
            'The configured CSRF header must be redacted.',
        );
    }

    public function testCaptureRedactsDefaultCsrfAndAuthKeyNames(): void
    {
        $collector = $this->makeCollector();

        $GLOBALS['_POST'] = ['_csrf' => 'form-secret'];
        $GLOBALS['_SESSION'] = [
            '__authKey' => 'auth-secret',
            '__id' => 7,
        ];

        try {
            $saved = $this->captureData($collector);
        } finally {
            unset($GLOBALS['_SESSION']);
        }

        self::assertSame(
            [
                '__authKey' => SensitiveDataRedactor::PLACEHOLDER,
                '__id' => 7,
            ],
            $saved['SESSION'] ?? null,
            "Yii's default auth-key session name must be redacted.",
        );
        self::assertSame(
            ['_csrf' => SensitiveDataRedactor::PLACEHOLDER],
            $saved['POST'] ?? null,
            "Yii's default CSRF form field must be redacted.",
        );
    }

    public function testCaptureRedactsDefaultHeaderBodyAndSuperglobalSecrets(): void
    {
        $collector = $this->makeCollector();

        $collector->displayVars = [
            '_GET',
            '_COOKIE',
            '_SERVER',
        ];

        $request = Yii::$app->getRequest();

        $request
            ->getHeaders()
            ->set('Authorization', 'Bearer header-secret');
        $request->setRawBody('{"password":"body-secret"}');
        $request->setBodyParams(['password' => 'body-secret']);

        $GLOBALS['_GET'] = ['token' => 'query-secret'];
        $GLOBALS['_COOKIE'] = ['session_id' => 'cookie-secret'];
        $GLOBALS['_SERVER'] = [
            'AWS_SECRET_ACCESS_KEY' => 'aws-secret',
            'DATABASE_HOST' => 'database.internal',
            'DATABASE_URL' => 'postgres://user:secret@example.test/app',
            'DB_PASSWORD' => 'database-secret',
            'passwordless_mode' => true,
            'tokenizer' => 'safe-tokenizer',
        ];

        $saved = $this->captureData($collector);

        $requestHeaders = $saved['requestHeaders'] ?? null;
        $requestBody = $saved['requestBody'] ?? null;
        $query = $saved['GET'] ?? null;
        $server = $saved['SERVER'] ?? null;

        self::assertIsArray(
            $requestHeaders,
            'Request headers must remain an array.',
        );
        self::assertIsArray(
            $requestBody,
            'Request body must remain an array.',
        );
        self::assertIsArray(
            $query,
            'Query parameters must remain an array.',
        );
        self::assertIsArray(
            $server,
            'Server variables must remain an array.',
        );

        $decodedBody = $requestBody['Decoded'] ?? null;

        self::assertIsArray(
            $decodedBody,
            'Decoded request body must remain an array.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $requestHeaders['authorization'] ?? null,
            'Authorization headers must be redacted without explicit configuration.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $decodedBody['password'] ?? null,
            'Nested body passwords must be redacted without explicit configuration.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $requestBody['Raw'] ?? null,
            'A raw body must be suppressed when its decoded representation contains a secret.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $query['token'] ?? null,
            'Query tokens must be redacted without explicit configuration.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $saved['COOKIE'] ?? null,
            'Cookie collections must be redacted without explicit configuration.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $server['DB_PASSWORD'] ?? null,
            'Environment-style database passwords must be redacted by the shared default policy.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $server['AWS_SECRET_ACCESS_KEY'] ?? null,
            'Cloud credential keys must be redacted by the shared default policy.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $server['DATABASE_URL'] ?? null,
            'Credential-bearing database URLs must be redacted by the shared default policy.',
        );
        self::assertSame(
            'database.internal',
            $server['DATABASE_HOST'] ?? null,
            'Non-credential database settings must remain visible.',
        );
        self::assertSame(
            'safe-tokenizer',
            $server['tokenizer'] ?? null,
            'Credential patterns must not redact words that merely contain token.',
        );
        self::assertTrue(
            $server['passwordless_mode'] ?? false,
            'Credential patterns must not redact passwordless feature flags.',
        );
    }

    public function testCaptureRedactsQueryValuesInEveryUrlCopyOfABoundPsr7Request(): void
    {
        $collector = $this->makeBoundCollector(
            new ServerRequest(
                queryParams: ['token' => 'query-secret'],
                serverParams: [
                    'HTTP_REFERER' => 'https://app.test/form?token=referer-secret&page=4',
                    'QUERY_STRING' => 'token=query-secret&page=4',
                    'REQUEST_URI' => '/stock?token=query-secret&page=4',
                ],
            ),
        );

        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->set('Referer', 'https://app.test/form?token=referer-secret&page=4');
        Yii::$app
            ->getResponse()
            ->getHeaders()
            ->set('Location', '/next?access_token=response-secret');

        $saved = $this->captureData($collector);

        self::assertStringNotContainsString(
            '-secret',
            Json::encode($saved),
            'No copy of a sensitive query value may reach the snapshot.',
        );
        self::assertSame(
            [
                'HTTP_REFERER' => 'https://app.test/form?token=%5Bredacted%5D&page=4',
                'QUERY_STRING' => 'token=%5Bredacted%5D&page=4',
                'REQUEST_URI' => '/stock?token=%5Bredacted%5D&page=4',
            ],
            $saved['SERVER'] ?? null,
            'Server parameters of the bound request must apply the URL policy.',
        );

        $requestHeaders = $saved['requestHeaders'] ?? null;
        $responseHeaders = $saved['responseHeaders'] ?? null;

        self::assertIsArray(
            $requestHeaders,
            'Request headers must remain an array.',
        );
        self::assertIsArray(
            $responseHeaders,
            'Response headers must remain an array.',
        );
        self::assertSame(
            'https://app.test/form?token=%5Bredacted%5D&page=4',
            $requestHeaders['referer'] ?? null,
            'The referrer header must apply the URL policy.',
        );
        self::assertSame(
            '/next?access_token=%5Bredacted%5D',
            $responseHeaders['Location'] ?? null,
            'The redirect location must apply the URL policy.',
        );
    }

    public function testCaptureRedactsQueryValuesInEveryUrlCopyOfAClassicRequest(): void
    {
        $collector = $this->makeCollector();

        MockerState::addCondition(
            'yii\\debug\\collectors',
            'headers_list',
            [],
            [
                'Location: https://app.test/next?token=response-secret&step=2',
                'malformed-line',
            ],
        );

        $request = Yii::$app->getRequest();

        $request
            ->getHeaders()
            ->set('Referer', 'https://app.test/form?token=referer-secret&page=4')
            ->add('X-Original-URL', '/form?api_key=original-secret')
            ->add('X-Original-URL', '/plain');

        $GLOBALS['_SERVER'] = [
            'HTTP_REFERER' => 'https://app.test/form?token=referer-secret&page=4',
            'HTTP_X_ORIGINAL_URL' => '/form?api_key=original-secret',
            'QUERY_STRING' => 'token=query-secret&page=4',
            'REDIRECT_QUERY_STRING' => 'token=query-secret&page=4',
            'REQUEST_URI' => '/form?token=query-secret&page=4',
            'SCRIPT_NAME' => '/index.php?token=not-a-url-variable',
        ];

        $saved = $this->captureData($collector);

        self::assertSame(
            [
                'HTTP_REFERER' => 'https://app.test/form?token=%5Bredacted%5D&page=4',
                'HTTP_X_ORIGINAL_URL' => '/form?api_key=%5Bredacted%5D',
                'QUERY_STRING' => 'token=%5Bredacted%5D&page=4',
                'REDIRECT_QUERY_STRING' => 'token=%5Bredacted%5D&page=4',
                'REQUEST_URI' => '/form?token=%5Bredacted%5D&page=4',
                'SCRIPT_NAME' => '/index.php?token=not-a-url-variable',
            ],
            $saved['SERVER'] ?? null,
            'Every URL-valued server variable must apply the URL policy.',
        );

        $requestHeaders = $saved['requestHeaders'] ?? null;

        self::assertIsArray(
            $requestHeaders,
            'Request headers must remain an array.',
        );
        self::assertSame(
            'https://app.test/form?token=%5Bredacted%5D&page=4',
            $requestHeaders['referer'] ?? null,
            'The referrer header must apply the URL policy.',
        );
        self::assertSame(
            ['/form?api_key=%5Bredacted%5D', '/plain'],
            $requestHeaders['x-original-url'] ?? null,
            'Every value of a repeated URL header must apply the URL policy.',
        );
        self::assertSame(
            [
                'Location' => 'https://app.test/next?token=%5Bredacted%5D&step=2',
                0 => 'malformed-line',
            ],
            $saved['responseHeaders'] ?? null,
            'The redirect location must apply the URL policy.',
        );
    }

    public function testCaptureRedactsSensitiveValuesFromBoundPsr7Request(): void
    {
        $collector = $this->makeBoundCollector(
            new ServerRequest(
                cookieParams: ['theme' => 'dark'],
                parsedBody: [
                    'password' => 'body-secret',
                    'title' => 'visible',
                ],
                queryParams: [
                    'page' => '2',
                    'token' => 'query-secret',
                ],
                serverParams: [
                    'DATABASE_HOST' => 'database.internal',
                    'DB_PASSWORD' => 'database-secret',
                    'HTTP_COOKIE' => 'theme=dark',
                ],
                uploadedFiles: [
                    'api_token' => new UploadedFile('token.txt', 'text/plain', UPLOAD_ERR_OK, 6),
                ],
            ),
        );

        $saved = $this->captureData($collector);

        $files = $saved['FILES'] ?? null;
        $post = $saved['POST'] ?? null;
        $query = $saved['GET'] ?? null;
        $server = $saved['SERVER'] ?? null;

        self::assertIsArray(
            $files,
            'Uploads must remain an array.',
        );
        self::assertIsArray(
            $post,
            'Body parameters must remain an array.',
        );
        self::assertIsArray(
            $query,
            'Query parameters must remain an array.',
        );
        self::assertIsArray(
            $server,
            'Server variables must remain an array.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $saved['COOKIE'] ?? null,
            'Cookie collections must be redacted whole.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $post['password'] ?? null,
            'Body passwords must be redacted.',
        );
        self::assertSame(
            'visible',
            $post['title'] ?? null,
            'Non-sensitive body parameters must remain visible.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $query['token'] ?? null,
            'Query tokens must be redacted.',
        );
        self::assertSame(
            '2',
            $query['page'] ?? null,
            'Non-sensitive query parameters must remain visible.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $server['DB_PASSWORD'] ?? null,
            'Environment-style passwords must be redacted.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $server['HTTP_COOKIE'] ?? null,
            'The raw cookie header must be redacted.',
        );
        self::assertSame(
            'database.internal',
            $server['DATABASE_HOST'] ?? null,
            'Non-credential server variables must remain visible.',
        );
        self::assertSame(
            SensitiveDataRedactor::PLACEHOLDER,
            $files['api_token'] ?? null,
            'Uploads under a credential field name must be redacted.',
        );
    }

    public function testCaptureRedactsTheAuthKeyNameOfALoadedUserComponent(): void
    {
        $collector = $this->makeCollector(['user' => ['identityClass' => Identity::class]]);

        Yii::$app->getUser()->authKeyParam = '__runtimeKey';

        $GLOBALS['_SESSION'] = ['__runtimeKey' => 'auth-secret'];

        try {
            $saved = $this->captureData($collector);
        } finally {
            unset($GLOBALS['_SESSION']);
        }

        self::assertSame(
            ['__runtimeKey' => SensitiveDataRedactor::PLACEHOLDER],
            $saved['SESSION'] ?? null,
            'The auth-key name of the loaded component must be redacted.',
        );
    }

    public function testCaptureReplacesAnUninspectableUrlValueWithTheRedactionMarker(): void
    {
        $collector = $this->makeBoundCollector(
            new ServerRequest(
                serverParams: [
                    'REDIRECT_URL' => ['/a?token=list-secret', '/b'],
                    'REQUEST_URI' => new stdClass(),
                    'UNENCODED_URL' => 404,
                ],
            ),
        );

        self::assertSame(
            [
                'REDIRECT_URL' => ['/a?token=%5Bredacted%5D', '/b'],
                'REQUEST_URI' => SensitiveDataRedactor::PLACEHOLDER,
                'UNENCODED_URL' => 404,
            ],
            $this->captureData($collector)['SERVER'] ?? null,
            'Objects must be replaced, lists redacted per item and other scalars kept.',
        );
    }

    public function testCaptureReturnsNullAfterShutdown(): void
    {
        $collector = $this->makeCollector();

        $collector->shutdown();

        self::assertNull(
            Captured::request($collector),
            'Stopped collector must record nothing.',
        );
    }

    public function testCaptureReturnsNullBeforeStartup(): void
    {
        $this->mockWebApplication();

        self::assertNull(
            Captured::request(new RequestCollector()),
            'Idle collector must record nothing.',
        );
    }

    public function testCaptureSurfacesConfiguredDisplayVars(): void
    {
        $collector = $this->makeCollector();

        $collector->displayVars = ['_GET'];
        $GLOBALS['_GET'] = ['q' => 'search-term'];

        $saved = $this->captureData($collector);

        self::assertSame(
            ['q' => 'search-term'],
            $saved['GET'] ?? null,
            'Configured displayVar must surface under its trimmed key.',
        );
    }

    public function testCensorArrayLeavesUnmatchedKeysUntouched(): void
    {
        $collector = $this->makeCollector();

        $collector->censoredVariableNames = ['Authorization'];

        $masked = $this->invoke(
            $collector,
            'censorArray',
            [
                [
                    'route' => 'site/index',
                    'statusCode' => 200,
                ],
            ],
        );

        self::assertSame(
            [
                'route' => 'site/index',
                'statusCode' => 200,
            ],
            $masked,
            'Unmatched keys must round-trip unchanged.',
        );
    }

    public function testCensorArrayMasksMatchedTopLevelKey(): void
    {
        $collector = $this->makeCollector();

        $collector->censoredVariableNames = ['_POST'];

        $masked = $this->invoke(
            $collector,
            'censorArray',
            [
                [
                    'POST' => ['password' => 'secret'],
                    'route' => 'site/login',
                ],
            ],
        );

        self::assertIsArray(
            $masked,
            'Censored payload must be an array.',
        );
        self::assertSame(
            '****',
            $masked['POST'] ?? null,
            'Matched key must be replaced by the censor string.',
        );
        self::assertSame(
            'site/login',
            $masked['route'] ?? null,
            'Non-matching keys must round-trip unchanged.',
        );
    }

    public function testCensorArrayMasksRequestBodyRawWhenRequestBodyKeyCensored(): void
    {
        $collector = $this->makeCollector();

        $collector->censoredVariableNames = ['requestBody.Decoded'];

        $masked = $this->invoke(
            $collector,
            'censorArray',
            [
                [
                    'requestBody' => [
                        'Content Type' => 'application/json',
                        'Decoded' => ['password' => 'secret'],
                        'Raw' => '{"password":"secret"}',
                    ],
                ],
            ],
        );

        self::assertIsArray(
            $masked,
            'Censored payload must be an array.',
        );

        $requestBody = $masked['requestBody'] ?? null;

        self::assertIsArray(
            $requestBody,
            'requestBody slot must be an array.',
        );
        self::assertSame(
            '****',
            $requestBody['Decoded'] ?? null,
            'Decoded slot must be masked.',
        );
        self::assertSame(
            '****',
            $requestBody['Raw'] ?? null,
            'Raw slot must be masked when any requestBody.* key is censored.',
        );
    }

    public function testCensorArrayReturnsEarlyWhenDataEmpty(): void
    {
        $collector = $this->makeCollector();

        $collector->censoredVariableNames = ['Authorization'];

        self::assertSame(
            [],
            $this->invoke(
                $collector,
                'censorArray',
                [[]],
            ),
            "Empty data must short-circuit to '[]'.",
        );
    }

    public function testCensorArrayReturnsEarlyWhenNoCensorList(): void
    {
        $collector = $this->makeCollector();

        $masked = $this->invoke(
            $collector,
            'censorArray',
            [
                ['route' => 'site/index'],
            ],
        );

        self::assertSame(
            ['route' => 'site/index'],
            $masked,
            'Empty censor list must short-circuit to the original payload.',
        );
    }

    /**
     * @param class-string $class Library class exposing the stable entry point.
     * @param 'protected'|'public' $visibility Access required by consumers or subclasses.
     */
    #[TestWith([RequestCollector::class, 'censorArray', 'protected'])]
    #[TestWith([RequestCollector::class, 'getFlashes', 'protected'])]
    #[TestWith([RequestCollector::class, 'normalizeResponseHeaders', 'protected'])]
    public function testExtensionEntryPointsRetainVisibility(string $class, string $method, string $visibility): void
    {
        $entry = new ReflectionMethod($class, $method);

        self::assertTrue(
            $visibility === 'public' ? $entry->isPublic() : $entry->isProtected(),
            "{$class}::{$method} must retain {$visibility} access for consuming applications.",
        );
    }

    public function testGetFlashesIgnoresClosedSessionWithoutBoundPsr7Request(): void
    {
        $collector = $this->makeCollector(['session' => ['class' => Session::class]]);

        $session = Yii::$app->session;

        $session->open();
        $session->removeAll();
        $session->setFlash('notice', 'Saved.');
        $session->close();

        $flashes = $this->invoke(
            $collector,
            'getFlashes',
        );

        $session->open();
        $session->destroy();

        self::assertSame(
            [],
            $flashes,
            "A closed session must yield '[]'.",
        );
    }

    public function testGetFlashesReadsClosedSessionWhenPsr7RequestIsBound(): void
    {
        $collector = $this->makeBoundCollector(
            new ServerRequest(),
            ['session' => ['class' => Session::class]],
        );

        $session = Yii::$app->session;

        $session->open();
        $session->removeAll();
        $session->setFlash('notice', 'Saved.');
        $session->close();

        $flashes = $this->invoke(
            $collector,
            'getFlashes',
        );

        $session->open();
        $session->destroy();

        self::assertSame(
            ['notice' => 'Saved.'],
            $flashes,
            'Flashes must be read from the data the closed session keeps.',
        );
    }

    public function testGetFlashesReturnsActiveFlashes(): void
    {
        $collector = $this->makeCollector(['session' => ['class' => Session::class]]);

        Yii::$app->session->open();
        Yii::$app->session->setFlash('success', 'Saved.');
        Yii::$app->session->setFlash('warning', 'Heads up.');

        $flashes = $this->invoke(
            $collector,
            'getFlashes',
        );

        self::assertIsArray(
            $flashes,
            'Flashes must be an array.',
        );
        self::assertSame(
            'Saved.',
            $flashes['success'] ?? null,
            "Flash 'success' must round-trip.",
        );
        self::assertSame(
            'Heads up.',
            $flashes['warning'] ?? null,
            "Flash 'warning' must round-trip.",
        );

        Yii::$app->session->close();
    }

    public function testGetFlashesReturnsEmptyWhenCountersAreNotArray(): void
    {
        $collector = $this->makeCollector(
            ['session' => ['class' => Session::class]],
        );

        $session = Yii::$app->session;

        $session->open();
        $session->set($session->flashParam, 'not-an-array');

        self::assertSame(
            [],
            $this->invoke(
                $collector,
                'getFlashes',
            ),
            "Non-array counters must collapse to '[]'.",
        );

        $session->close();
    }

    public function testGetFlashesReturnsEmptyWhenSessionIsInactive(): void
    {
        $collector = $this->makeCollector(
            ['session' => ['class' => Session::class]],
        );

        Yii::$app->session->close();

        self::assertSame(
            [],
            $this->invoke(
                $collector,
                'getFlashes',
            ),
            "Inactive session must yield '[]'.",
        );
    }

    public function testGetFlashesReturnsEmptyWhenSessionIsNotConfigured(): void
    {
        $collector = $this->makeCollector();

        // Remove the core definition entirely so the lookup exercises the undefined-component path.
        Yii::$app->clear('session');

        self::assertSame(
            [],
            $this->invoke(
                $collector,
                'getFlashes',
            ),
            "Missing session component must yield '[]'.",
        );
    }

    public function testIdPairsWithTheRequestPanel(): void
    {
        self::assertSame(
            'request',
            (new RequestCollector())->id(),
            "Stable ID must be 'request'.",
        );
    }

    public function testNormalizeGlobalValueCollapsesEmptyValuesToEmptyArray(): void
    {
        foreach ([null, false, '', [], 0, '0'] as $empty) {
            self::assertSame(
                [],
                $this->invokeStatic(
                    RequestCollector::class,
                    'normalizeGlobalValue',
                    [$empty],
                ),
                "Empty value must collapse to '[]'.",
            );
        }
    }

    public function testNormalizeGlobalValuePassesThroughNonEmptyValues(): void
    {
        self::assertSame(
            ['a' => 1],
            $this->invokeStatic(
                RequestCollector::class,
                'normalizeGlobalValue',
                [['a' => 1]],
            ),
            'Non-empty arrays must round-trip unchanged.',
        );
        self::assertSame(
            'value',
            $this->invokeStatic(
                RequestCollector::class,
                'normalizeGlobalValue',
                ['value'],
            ),
            'Non-empty strings must round-trip unchanged.',
        );
        self::assertSame(
            42,
            $this->invokeStatic(
                RequestCollector::class,
                'normalizeGlobalValue',
                [42],
            ),
            'Non-zero numbers must round-trip unchanged.',
        );
    }

    public function testNormalizeResponseHeadersAcceptsValuesWithoutSeparatorWhitespace(): void
    {
        $collector = $this->makeCollector();

        self::assertSame(
            ['X-Foo' => 'a'],
            $this->invoke($collector, 'normalizeResponseHeaders', [['X-Foo:a']]),
            'Header value must be parsed without separator whitespace.',
        );
    }

    public function testNormalizeResponseHeadersAggregatesDuplicates(): void
    {
        $collector = $this->makeCollector();

        $headers = $this->invoke(
            $collector,
            'normalizeResponseHeaders',
            [
                [
                    'X-Foo: a',
                    'X-Foo: b',
                    'X-Foo: c',
                ],
            ],
        );

        self::assertSame(
            [
                'X-Foo' => [
                    'a',
                    'b',
                    'c',
                ],
            ],
            $headers,
            'Duplicate names must aggregate into a list.',
        );
    }

    public function testNormalizeResponseHeadersAppendsToExistingArray(): void
    {
        $collector = $this->makeCollector();

        $headers = $this->invoke(
            $collector,
            'normalizeResponseHeaders',
            [
                [
                    'X-Foo: a',
                    'X-Foo: b',
                    'X-Foo: c',
                    'X-Foo: d',
                ],
            ],
        );

        self::assertSame(
            [
                'X-Foo' => [
                    'a',
                    'b',
                    'c',
                    'd',
                ],
            ],
            $headers,
            'Third+ duplicate values must append to the existing list.',
        );
    }

    public function testNormalizeResponseHeadersMasksCensoredHeader(): void
    {
        $collector = $this->makeCollector();

        $collector->censoredVariableNames = ['X-Secret'];

        $headers = $this->invoke(
            $collector,
            'normalizeResponseHeaders',
            [
                [
                    'Content-Type: application/json',
                    'X-Secret: sensitive',
                ],
            ],
        );

        self::assertIsArray(
            $headers,
            'Header map must be an array.',
        );
        self::assertSame(
            'application/json',
            $headers['Content-Type'] ?? null,
            'Non-censored value must round-trip verbatim.',
        );
        self::assertSame(
            '****',
            $headers['X-Secret'] ?? null,
            'Censored header value must be masked.',
        );
    }

    public function testNormalizeResponseHeadersPreservesMalformedLinesAtIntegerKeys(): void
    {
        $collector = $this->makeCollector();

        $headers = $this->invoke(
            $collector,
            'normalizeResponseHeaders',
            [
                [
                    'HTTP/1.1 200 OK',
                    'X-Foo: bar',
                ],
            ],
        );

        self::assertIsArray(
            $headers,
            "'Header map' must be an array.",
        );
        self::assertSame(
            'HTTP/1.1 200 OK',
            $headers[0] ?? null,
            'Bare line without colon must land at an int-keyed slot.',
        );
        self::assertSame(
            'bar',
            $headers['X-Foo'] ?? null,
            'Well-formed line must land at the named slot.',
        );
    }

    public function testNormalizeResponseHeadersReturnsEmptyArrayForEmptyInput(): void
    {
        $collector = $this->makeCollector();

        self::assertSame(
            [],
            $this->invoke($collector, 'normalizeResponseHeaders', [[]]),
            "Empty input must yield '[]'.",
        );
    }

    public function testNormalizeTopLevelDataDropsIntKeyedEntries(): void
    {
        self::assertSame(
            [
                'route' => 'site/index',
                'statusCode' => 200,
            ],
            $this->invokeStatic(
                RequestCollector::class,
                'normalizeTopLevelData',
                [
                    [
                        'route' => 'site/index',
                        0 => 'drop-me',
                        'statusCode' => 200,
                    ],
                ],
            ),
            'Int-keyed entries must be dropped.',
        );
    }

    public function testPsr7VariableReadsCookieParamsFromBoundRequest(): void
    {
        $GLOBALS['_COOKIE'] = ['stale' => 'cookie'];

        self::assertSame(
            ['theme' => 'dark'],
            $this->invokeStatic(
                RequestCollector::class,
                'psr7Variable',
                [new ServerRequest(cookieParams: ['theme' => 'dark']), '_COOKIE'],
            ),
            'Cookies must come from the bound request.',
        );
    }

    /**
     * Extracts the captured payload, failing when the started collector produces no snapshot.
     *
     * @param RequestCollector $collector Started collector.
     *
     * @return array<array-key, mixed> Captured payload.
     */
    private function captureData(RequestCollector $collector): array
    {
        $snapshot = Captured::request($collector);

        self::assertNotNull(
            $snapshot,
            'Started collector must capture a snapshot.',
        );

        return $snapshot->data();
    }

    /**
     * Creates a started collector whose request exposes a bound PSR-7 server request, as the bridge request does.
     *
     * @param object $psr7Request Value returned as the bound PSR-7 server request.
     * @param array<string, mixed> $components Extra application components.
     *
     * @return RequestCollector Started collector.
     */
    private function makeBoundCollector(object $psr7Request, array $components = []): RequestCollector
    {
        return $this->makeCollector(
            [
                'request' => [
                    'class' => BridgeRequest::class,
                    'psr7Request' => $psr7Request,
                ],
                ...$components,
            ],
        );
    }

    /**
     * Creates a started collector on top of a mocked web application.
     *
     * @param array<string, mixed> $components Extra application components.
     *
     * @return RequestCollector Started collector.
     */
    private function makeCollector(array $components = []): RequestCollector
    {
        $this->mockWebApplication(['components' => $components]);

        $collector = new RequestCollector();

        $collector->startup();

        return $collector;
    }
}
