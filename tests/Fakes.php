<?php

namespace OCA\Duo\Tests;

use Duo\DuoUniversal\Client;
use OCA\Duo\Service\ConfigService;
use OCA\Duo\Service\DuoService;
use OCP\IConfig;
use OCP\ILogger;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;

class FakeSession implements ISession {
    public $data = [];
    public function set($key, $value) { $this->data[$key] = $value; }
    public function get($key) { return $this->data[$key] ?? null; }
    public function exists($key) { return array_key_exists($key, $this->data); }
    public function remove($key) { unset($this->data[$key]); }
}

class FakeConfig implements IConfig {
    /** @var array app values for the 'duo' app */
    public $app = [];
    /** @var array system values (config.php) */
    public $system = [];

    public function getSystemValue($key, $default = '') {
        return array_key_exists($key, $this->system) ? $this->system[$key] : $default;
    }
    public function getAppKeys($appName) { return array_keys($this->app); }
    public function getAppValue($appName, $key, $default = '') {
        return array_key_exists($key, $this->app) ? $this->app[$key] : $default;
    }
    public function setAppValue($appName, $key, $value) {
        // ownCloud stores app values as strings (false becomes '')
        $this->app[$key] = (string)$value;
    }
    public function deleteAppValue($appName, $key) { unset($this->app[$key]); }
    public function deleteAppValues($appName) { $this->app = []; }
}

class FakeLogger implements ILogger {
    public $errors = [];
    public $warnings = [];
    public function error($message, array $context = []) { $this->errors[] = [$message, $context]; }
    public function warning($message, array $context = []) { $this->warnings[] = [$message, $context]; }
}

class FakeRequest implements IRequest {
    /** @var array query/body parameters */
    public $params = [];
    /** @var array $_SERVER-style values, read by the app via $request->server */
    public $server = [];

    public function __construct(array $params = [], array $server = []) {
        $this->params = $params;
        $this->server = $server;
    }
    public function getParam($key, $default = null) {
        return array_key_exists($key, $this->params) ? $this->params[$key] : $default;
    }
}

class FakeUrlGenerator implements IURLGenerator {
    public $calls = [];
    public $url = 'https://cloud.example.com/index.php/login/challenge/duo';
    public function linkToRouteAbsolute($routeName, $arguments = []) {
        $this->calls[] = [$routeName, $arguments];
        return $this->url;
    }
}

class FakeUserSession implements \OCP\IUserSession {
    public $user;
    public function __construct($user = null) { $this->user = $user; }
    public function getUser() { return $this->user; }
}

class FakeUser implements IUser {
    private $uid;
    private $backend;
    public function __construct($uid = 'alice', $backend = 'Database') {
        $this->uid = $uid;
        $this->backend = $backend;
    }
    public function getUID() { return $this->uid; }
    public function getBackendClassName() { return $this->backend; }
}

/**
 * DuoService with the Duo SDK client swapped for a test double, so nothing
 * talks to Duo over the network.
 */
class TestableDuoService extends DuoService {
    /** @var Client|null */
    public $client;

    protected function buildDuoClient(): Client {
        return $this->client;
    }
}

/** Builds a DuoService and its collaborators with sensible defaults. */
class Harness {
    /** @var FakeConfig */ public $config;
    /** @var FakeLogger */ public $logger;
    /** @var FakeSession */ public $session;
    /** @var FakeRequest */ public $request;
    /** @var FakeUrlGenerator */ public $urlGenerator;
    /** @var ConfigService */ public $configService;

    public function __construct(array $params = [], array $server = []) {
        $this->config = new FakeConfig();
        $this->logger = new FakeLogger();
        $this->session = new FakeSession();
        $this->request = new FakeRequest($params, $server);
        $this->urlGenerator = new FakeUrlGenerator();
        $this->configService = new ConfigService($this->logger, 'duo', $this->config);
    }

    public function service(): DuoService {
        return new DuoService('duo', $this->configService, $this->session, $this->urlGenerator, $this->request);
    }

    public function testableService(Client $client): TestableDuoService {
        $service = new TestableDuoService('duo', $this->configService, $this->session, $this->urlGenerator, $this->request);
        $service->client = $client;
        return $service;
    }
}
