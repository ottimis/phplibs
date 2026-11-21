<?php

namespace ottimis\phplibs;

use Aws\CloudWatchLogs\CloudWatchLogsClient;
use Aws\Credentials\CredentialProvider;
use Exception;
use Gelf\Logger as GelfLogger;
use Gelf\Publisher;
use Gelf\Transport\TcpTransport;
use Gelf\Transport\UdpTransport;
use JsonException;
use RuntimeException;
use Slim\Psr7\Response;

class Logger
{
    private static ?self $instance = null;
    /**
     * @var string $appName
     */
    protected string $serviceName;
    /**
     * @var string $logDriver
     */
    protected string $logDriver = "db";
    protected string $logTagName;
    /**
     * @var string $logStashEndpoint
     */
    protected string $logStashEndpoint = "logstash.logs:8080";
    protected CloudWatchLogsClient $CloudWatchClient;
    protected string $logGroupName;
    protected string $logStreamName;
    protected bool $sentryInitialized = false;

    // Gelf Logger
    protected UdpTransport | TcpTransport $GelfTransport;
    protected Publisher $GelfPublisher;
    protected GelfLogger $GelfLogger;

    public function __construct($appName = "default")
    {
        $this->serviceName = $appName !== "default" ? $appName : (getenv("LOG_SERVICE_NAME") ?: "default");
        $this->logDriver = getenv("LOG_DRIVER") ?: "local";
        $this->logTagName = getenv("LOG_TAG_NAME") ?: "service_name";
        $this->logStashEndpoint = getenv("LOG_ENDPOINT") ?: "logstash.logs:8080";

        $this->initializeDriver();
    }

    /**
     * Initialize the driver
     */
    protected function initializeDriver(): void
    {
        if ($this->logDriver === "aws") {
            $this->logGroupName = "$this->serviceName-log-group";
            $this->logStreamName = "$this->serviceName-log-stream";
            $config = [
                'version' => 'latest',
                'region' => getenv("AWS_REGION") ?: 'eu-central-1',
            ];
            if (!empty(getenv('AWS_PROFILE_NAME')) && Env::isLocal()) {
                $config['credentials'] = CredentialProvider::sso(getenv('AWS_PROFILE_NAME'));
            }
            $this->CloudWatchClient = new CloudWatchLogsClient($config);
        } else if ($this->logDriver === "gelf") {
            $this->GelfTransport = new UdpTransport(
                getenv("GELF_HOST"),
                getenv("GELF_PORT"),
                UdpTransport::CHUNK_SIZE_LAN
            );
            $this->GelfPublisher = new Publisher($this->GelfTransport);
            $this->GelfLogger = new GelfLogger($this->GelfPublisher, [
                $this->logTagName => $this->serviceName,
            ]);
        } else if ($this->logDriver === "gelf-tcp") {
            $this->GelfTransport = new TcpTransport(
                getenv("GELF_HOST"),
                getenv("GELF_PORT")
            );
            $this->GelfPublisher = new Publisher($this->GelfTransport);
            $this->GelfLogger = new GelfLogger($this->GelfPublisher, [
                $this->logTagName => $this->serviceName,
            ]);
        }

        // Initialize Sentry (runs in parallel with any LOG_DRIVER)
        $sentryDsn = getenv("SENTRY_DSN");
        if (!empty($sentryDsn)) {
            try {
                \Sentry\init([
                    'dsn' => $sentryDsn,
                    'environment' => getenv("SENTRY_ENVIRONMENT") ?: 'production',
                    'release' => getenv("SENTRY_RELEASE") ?: null,
                    'traces_sample_rate' => (float)(getenv("SENTRY_TRACES_SAMPLE_RATE") ?: 0.0),
                    'server_name' => gethostname(),
                    // Oscura body/query/header della richiesta e i context
                    // prima dell'invio (il body viene allegato di default).
                    'before_send' => static fn(\Sentry\Event $event, ?\Sentry\EventHint $hint = null): \Sentry\Event => Redactor::sentryEvent($event, $hint),
                ]);
                \Sentry\configureScope(function (\Sentry\State\Scope $scope): void {
                    $scope->setTag('service', $this->serviceName);
                });
                $this->sentryInitialized = true;
            } catch (\Throwable $e) {
                error_log("Sentry initialization failed: " . $e->getMessage());
            }
        }
    }

    /**
     * Get the singleton instance of the class if it exists, otherwise create it
     *
     * @param string $appName Name of the application
     * @return self
     */
    public static function getInstance(string $appName = "default"): self
    {
        if (self::$instance === null) {
            self::$instance = new self($appName);
        }

        return self::$instance;
    }

    /**
     * Create new instance of the class
     *
     * @param string $appName Name of the application
     * @return self
     */
    public static function createNew(string $appName = "default"): self
    {
        return new self($appName);
    }

    /**
     * This function log (info) text in logtail
     *
     * @param mixed $note
     * @param mixed $code [optional]
     *
     * @return bool|void
     * @throws Exception
     */
    public function log(string $note, string|null $code = null, $data = array())
    {
        $data = (array)Redactor::redact($data);
        if ($this->logDriver === "logstash") {
            $this->logstashSend(array_merge([
                'level' => 'info',
                'code' => $code,
                'note' => $note,
            ], $data));
        } else if ($this->logDriver === "aws") {
            $this->awsCloudWatchSend(array_merge([
                'level' => 'info',
                'code' => $code,
                'note' => $note,
            ], $data));
        } else if ($this->logDriver === "gelf" || $this->logDriver === "gelf-tcp") {
            $this->GelfLogger->info($note, self::gelfContext($data));
        } else if ($this->logDriver === "db") {
            $db = new dataBase();
            $sql = sprintf(
                "INSERT INTO logs (`type`, `note`, `code`) VALUES (1, '%s', %s)",
                $db->real_escape_string($note),
                is_null($code) ? "NULL" : "'" . $db->real_escape_string($code) . "'"
            );
            $ret = $db->query($sql);
            if ($ret) {
                return true;
            }

            $error = $db->error();
            throw new RuntimeException("Errore nella registrazione dell'errore...( $error ) Brutto!", 1);
        }
        error_log("$note $code");
    }

    /**
     * This function log (warning) text in logtail
     *
     * @param mixed $note
     * @param mixed $code [optional]
     *
     * @return void|boolean
     * @throws Exception|RuntimeException
     */
    public function warning(string $note, string|null $code = null, $data = array())
    {
        $data = (array)Redactor::redact($data);
        $backtrace = json_encode(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), JSON_THROW_ON_ERROR);

        if ($this->logDriver === "logstash") {
            $this->logstashSend(array_merge([
                'level' => 'warning',
                'code' => $code,
                'note' => $note,
                'stacktrace' => $backtrace,
            ], $data));
        } else if ($this->logDriver === "aws") {
            $this->awsCloudWatchSend(array_merge([
                'level' => 'warning',
                'code' => $code,
                'note' => $note,
                'stacktrace' => $backtrace,
            ], $data));
        } else if ($this->logDriver === "gelf" || $this->logDriver === "gelf-tcp") {
            $context = self::gelfContext($data);
            $context['stacktrace'] = $backtrace;
            $this->GelfLogger->warning($note, $context);
        } else if ($this->logDriver === "db") {
            $db = new dataBase();
            $sql = sprintf(
                "INSERT INTO logs (`type`, `stacktrace`, `note`, `code`) VALUES (2, '%s', '%s', %s)",
                $db->real_escape_string($backtrace),
                $db->real_escape_string($note),
                is_null($code) ? "NULL" : "'" . $db->real_escape_string($code) . "'"
            );
            $ret = $db->query($sql);
            Notify::notify("Logger warning", array("note" => $note));
            if ($ret) {
                return true;
            }

            $error = $db->error();
            throw new RuntimeException("Errore nella registrazione dell'errore...( $error ) Brutto!", 1);
        }
        error_log("$note $code");
    }

    /**
     * This function log (error) text in logtail
     *
     * @param mixed $note
     * @param mixed $code [optional]
     *
     * @return bool|void
     * @throws Exception
     */
    public function error(string $note, string|null $code = null, $data = array(), ?\Throwable $exception = null)
    {
        $data = (array)Redactor::redact($data);
        Notify::notify("Logger error", array("note" => $note));

        $backtrace = json_encode(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), JSON_THROW_ON_ERROR);

        if ($this->logDriver === "logstash") {
            $this->logstashSend(array_merge([
                'level' => 'error',
                'code' => $code,
                'note' => $note,
                'stacktrace' => $backtrace,
            ], $data));
        } else if ($this->logDriver === "aws") {
            $this->awsCloudWatchSend(array_merge([
                'level' => 'error',
                'code' => $code,
                'note' => $note,
                'stacktrace' => $backtrace,
            ], $data));
        } else if ($this->logDriver === "gelf" || $this->logDriver === "gelf-tcp") {
            $context = self::gelfContext($data);
            $context['stacktrace'] = $backtrace;
            $this->GelfLogger->error($note, $context);
        } else if ($this->logDriver === "db") {
            $db = new dataBase();
            $sql = sprintf(
                "INSERT INTO logs (`type`, `stacktrace`, `note`, `code`) VALUES (3, '%s', '%s', %s)",
                $db->real_escape_string($backtrace),
                $db->real_escape_string($note),
                is_null($code) ? "NULL" : "'" . $db->real_escape_string($code) . "'"
            );
            $ret = $db->query($sql);
            if ($ret) {
                return true;
            }

            $error = $db->error();
            throw new RuntimeException("Errore nella registrazione dell'errore...( $error ) Brutto!", 1);
        }

        // Send to Sentry (in parallel with any LOG_DRIVER)
        if ($this->sentryInitialized) {
            try {
                \Sentry\withScope(function (\Sentry\State\Scope $scope) use ($note, $code, $data, $exception): void {
                    if ($code !== null) {
                        $scope->setTag('error_code', $code);
                    }
                    if (!empty($data)) {
                        $scope->setContext('extra_data', $data);
                    }
                    if ($exception !== null) {
                        \Sentry\captureException($exception);
                    } else {
                        \Sentry\captureMessage($note, \Sentry\Severity::error());
                    }
                });
            } catch (\Throwable $e) {
                error_log("Sentry capture failed: " . $e->getMessage());
            }
        }

        error_log($note . " $code\r\n Stacktrace: " . $backtrace);
    }

    /**
     * This function reads the logs table of the db and returns a list of these
     *
     * @param array $req : type, datetime, limit
     * @param bool $array [optional]
     *
     * @return string
     */
    public static function listLogs(array $req = array(), bool $array = false): string
    {
        $utils = new Utils();

        $arSql = array(
            "select" => ["l.*"],
            "from" => "logs l",
            "order" => "id desc"
        );

        if (isset($req['where'])) {
            $arSql['where'] = $req['where'];
        }

        if (isset($req['type'])) {
            $arSql['where'] = array(
                array(
                    "field" => "type",
                    "value" => $req['type'],
                )
            );
        }

        if (!empty($req['limit'])) {
            $arSql['limit'] = array(0, $req['limit']);
        }

        $arrSql = $utils->dbSelect($arSql);

        if (!$array) {
            if (count($arrSql['data']) === 1) {
                $arrSql[] = $arrSql;
            }
            $ret = '';
            foreach ($arrSql['data'] as $value) {
                $ret .= self::prepareHtml($value);
            }
            return self::prepareHeader() . $ret;
        }

        return $arrSql;
    }

    /**
     * This function prepare the html code for every single row of the logs table
     *
     * @param mixed $log
     *
     * @return string
     * @throws JsonException
     */
    private static function prepareHtml(mixed $log): string
    {
        $text = "<b>" . date("d-m-Y - H:i:s", strtotime($log['datetime'])) . "</b>";
        if ($log['code'] !== "") {
            $text .= " - Code: <b>" . $log['code'] . "</b>";
        }
        if ($log['note'] !== "") {
            $text .= "<br><code>" . $log['note'] . "</code> ";
        }
        if ($log['stacktrace']) {
            $text .= "<br>Stacktrace: " . json_encode(json_decode($log['stacktrace'], true, 512, JSON_THROW_ON_ERROR)[1], JSON_THROW_ON_ERROR);
        }
        return "<p class=\"c-" . $log['type'] . "\">" . $text . "</p><hr>";
    }

    /**
     * This function prepare the html header for every single row of the logs table
     *
     * @return string
     */
    private static function prepareHeader(): string
    {
        return "<!doctype html>
              <html lang='it'>
              <head>
              <style>
                body {padding:5px; font-family:arial,sans-serif;}
                .c-1 {color:#259d00;}
                .c-2 {color:#d8a00d;}
                .c-3 {color:#d81304;}
              </style>
              <title>OGLogs</title>
              </head>
              <body>";
    }


    public static function api($app): void
    {
        $secureMW = function ($request, $handler) {
            // Doppia cintura: serve il flag esplicito E non essere in produzione.
            // Un LOGS_UI_ENABLED dimenticato in un ConfigMap di produzione non apre nulla.
            if (!Env::flag('LOGS_UI_ENABLED') || Env::isProduction()) {
                return new Response()
                    ->withStatus(404);
            }
            return $handler->handle($request);
        };
        $app->group('/logs', function ($group) {
            $group->get('', function ($request, $response) {
                $logs = self::listLogs(array("limit" => 1000));

                $response->getBody()->write($logs);
                return $response
                    ->withHeader('Content-Type', 'text/html');
            });
            $group->get('/{code}', function ($request, $response, $args) {
                $where[] = array(
                    "field" => "code",
                    "value" => $args['code']
                );
                $logs = self::listLogs(array("where" => $where));

                $response->getBody()->write($logs);
                return $response
                    ->withHeader('Content-Type', 'text/html');
            });
        })->add($secureMW);
    }

    /**
     * Rende le chiavi di $data accettabili come campi aggiuntivi GELF.
     *
     * Il Publisher di gelf-php valida ogni messaggio e lo rifiuta interamente
     * (RuntimeException "Message is invalid") se un campo aggiuntivo si chiama
     * `id` (riservato dalla spec) o contiene caratteri fuori da [\w.-]. Una
     * chiave intera (array lista) fa invece fallire setAdditional(string).
     * Le chiavi vengono quindi rinominate, mai scartate: `id` → `ctx_id`,
     * caratteri non ammessi → `_`, chiave vuota → `ctx_`, chiave intera
     * `0` → `ctx_0` (PHP riconverte la stringa `'0'` in intero). In caso di
     * collisione con una chiave esistente si antepone altro `ctx_`.
     * Da chiamare dopo Redactor::redact(): l'oscuramento lavora sui nomi originali.
     */
    private static function gelfContext(array $data): array
    {
        $context = [];
        foreach ($data as $key => $value) {
            $safe = preg_replace('/[^\w.\-]/', '_', (string)$key);
            if ($safe === '' || $safe === 'id' || is_int(array_key_first([$safe => 0]))) {
                $safe = 'ctx_' . $safe;
            }
            if ($safe !== (string)$key) {
                while (array_key_exists($safe, $data) || array_key_exists($safe, $context)) {
                    $safe = 'ctx_' . $safe;
                }
            }
            $context[$safe] = $value;
        }

        return $context;
    }

    /**
     * @throws JsonException
     */
    private function logstashSend($data): void
    {
        $data['hostname'] = gethostname();
        $data['service'] = $this->serviceName;
        $curl = curl_init($this->logStashEndpoint);
        curl_setopt($curl, CURLOPT_POST, 1);
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data, JSON_THROW_ON_ERROR));
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_TIMEOUT, 1);
        curl_exec($curl);
        if (curl_errno($curl)) {
            $error_msg = curl_error($curl);
            Notify::notify("Logstash error", array("note" => $error_msg));
        }
    }

    /**
     * @throws JsonException
     */
    private function awsCloudWatchSend($data): void
    {
        $logEvent = [
            'logGroupName' => $this->logGroupName,
            'logStreamName' => $this->logStreamName,
            'logEvents' => [
                [
                    'timestamp' => round(microtime(true) * 1000),
                    'message' => json_encode($data, JSON_THROW_ON_ERROR),
                ],
            ],
        ];
        try {
            $this->CloudWatchClient->putLogEvents($logEvent);
        } catch (Exception $e) {
            Notify::notify("CloudWatch error", array("note" => $e->getMessage()));
        }
    }

    /**
     * Prevent the instance from being cloned
     */
    private function __clone() {}

    /**
     * Prevent from being unserialized
     * @throws RuntimeException
     */
    public function __wakeup()
    {
        throw new RuntimeException("Cannot unserialize a singleton.");
    }
}
