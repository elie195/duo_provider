<?php

/**
 * @author El-ad Blech <elie@theinfamousblix.com>
 *
 * Duo MFA
 *
 * This code is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License, version 3,
 * as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License, version 3,
 * along with this program.  If not, see <http://www.gnu.org/licenses/>
 *
 */

namespace OCA\Duo\Controller;

use OCA\Duo\Service\ConfigService;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Controller;

class AdminController extends Controller {

    /** Settings that are on/off switches, shown as on/off in the log */
    private const SWITCHES = ['globalEnabled', 'ipEnabled', 'ldapEnabled', 'netbiosEnabled', 'autoRedirect'];

    /** @var ConfigService */
    private $configService;

    /** @var IUserSession */
    private $userSession;

    /**
     * @param string $AppName
     * @param IRequest $request
     * @param ConfigService $configService
     * @param IUserSession $userSession
     */
    public function __construct($AppName, IRequest $request, ConfigService $configService, IUserSession $userSession) {
        parent::__construct($AppName, $request);
        $this->configService = $configService;
        $this->userSession = $userSession;
    }

    /**
     * @param string $client_id
     * @param string $client_secret
     * @param string $host
     * @param bool $globalEnabled
     * @param bool $ipEnabled
     * @param bool $ldapEnabled
     * @param string $ipList
     * @param string $networkList
     * @param string $netbiosDomain
     * @param bool $netbiosEnabled
     * @param bool $autoRedirect
     * @return DataResponse
     */
    public function saveSettings($client_id, $client_secret, $host, $globalEnabled, $ipEnabled, $ldapEnabled, $ipList, $networkList, $netbiosDomain, $netbiosEnabled, $autoRedirect = false) {
        $new = [
            'client_id'      => $client_id,
            'client_secret'  => $client_secret,
            'host'           => $host,
            'globalEnabled'  => $globalEnabled,
            'ipEnabled'      => $ipEnabled,
            'ldapEnabled'    => $ldapEnabled,
            'ipList'         => $ipList,
            'networkList'    => $networkList,
            'netbiosDomain'  => $netbiosDomain,
            'netbiosEnabled' => $netbiosEnabled,
            'autoRedirect'   => $autoRedirect,
        ];

        $changes = [];
        foreach ($new as $key => $value) {
            $old = $this->configService->getAppValue($key);
            if (in_array($key, self::SWITCHES, true)) {
                $wasOn = $old == true;
                $isOn = $value == true;
                if ($wasOn !== $isOn) {
                    $changes[] = "$key " . ($wasOn ? 'on' : 'off') . ' -> ' . ($isOn ? 'on' : 'off');
                }
            } elseif ((string)$old !== (string)$value) {
                // Never write the secret to the log
                $changes[] = $key === 'client_secret'
                    ? 'client_secret changed'
                    : "$key '" . $old . "' -> '" . $value . "'";
            }
            $this->configService->setAppValue($key, $value);
        }

        // Settings that weaken or disable 2FA should leave a trace
        if (!empty($changes)) {
            $this->configService->warn('Duo settings changed by ' . $this->currentUid() . ': ' . implode(', ', $changes));
        }
        return new DataResponse(['status' => 'success']);
    }

    /**
     * @return DataResponse
     */
    public function resetSettings() {
        $this->configService->deleteAppValues();
        $this->configService->warn('Duo settings cleared by ' . $this->currentUid() . ': the Duo app is now disabled, so Duo is off for all users');
        return new DataResponse(['status' => 'success']);
    }

    private function currentUid() {
        $user = $this->userSession->getUser();
        return $user === null ? '(unknown user)' : $user->getUID();
    }

}
