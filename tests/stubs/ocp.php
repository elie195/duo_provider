<?php
/**
 * Minimal stand-ins for the ownCloud public API (OCP) used by the app.
 * Only the methods the app calls are declared. Keep signatures compatible
 * with ownCloud 10 so the app code under test is unchanged.
 */

namespace OCP {
    interface IUser {
        public function getUID();
        public function getBackendClassName();
    }

    interface ISession {
        public function set($key, $value);
        public function get($key);
        public function exists($key);
        public function remove($key);
    }

    interface IURLGenerator {
        public function linkToRouteAbsolute($routeName, $arguments = []);
    }

    interface IRequest {
        public function getParam($key, $default = null);
    }

    interface IConfig {
        public function getSystemValue($key, $default = '');
        public function getAppKeys($appName);
        public function getAppValue($appName, $key, $default = '');
        public function setAppValue($appName, $key, $value);
        public function deleteAppValue($appName, $key);
        public function deleteAppValues($appName);
    }

    interface IUserSession {
        /** @return IUser|null */
        public function getUser();
    }

    interface ILogger {
        public function error($message, array $context = []);
        public function warning($message, array $context = []);
    }

    /** Records assigned variables instead of rendering. */
    class Template {
        public $app;
        public $name;
        public $vars = [];

        public function __construct($app, $name) {
            $this->app = $app;
            $this->name = $name;
        }

        public function assign($key, $value) {
            $this->vars[$key] = $value;
            return true;
        }
    }

    class Util {
        public static $scripts = [];
        public static $styles = [];

        public static function addScript($application, $file = null) {
            self::$scripts[] = [$application, $file];
        }

        public static function addStyle($application, $file = null) {
            self::$styles[] = [$application, $file];
        }
    }
}

namespace OCP\Authentication\TwoFactorAuth {
    use OCP\IUser;

    interface IProvider {
        public function getId();
        public function getDisplayName();
        public function getDescription();
        public function getTemplate(IUser $user);
        public function verifyChallenge(IUser $user, $challenge);
        public function isTwoFactorAuthEnabledForUser(IUser $user);
    }
}

namespace OCP\AppFramework {
    use OCP\IRequest;

    abstract class Controller {
        protected $appName;
        protected $request;

        public function __construct($appName, IRequest $request) {
            $this->appName = $appName;
            $this->request = $request;
        }
    }
}

namespace OCP\AppFramework\Http {
    class DataResponse {
        private $data;

        public function __construct($data = []) {
            $this->data = $data;
        }

        public function getData() {
            return $this->data;
        }
    }

    class TemplateResponse {
    }
}
