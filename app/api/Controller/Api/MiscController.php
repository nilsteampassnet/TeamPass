<?php
/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This library is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * ---
 *
 * @project   Teampass
 * @version    API
 *
 * @file      MiscController.php
 * ---
 *
 * @author    Nils Laumaillé (nils@teampass.net)
 *
 * @copyright 2009-2026 Teampass.net
 *
 * @license   https://spdx.org/licenses/GPL-3.0-only.html#licenseText GPL-3.0
 * ---
 *
 * @see       https://www.teampass.net
 */

use Symfony\Component\HttpFoundation\Request AS symfonyRequest;

class MiscController extends BaseController
{
    /** Return the authenticated caller's global capabilities without opening the vault. */
    public function capabilitiesAction(array $userData, array $settings): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            $this->sendProblem(405, 'Method not supported', ['Allow: GET']);
            return;
        }

        try {
            require_once API_ROOT_PATH . '/Model/ApiCapabilitiesModel.php';
            require_once API_ROOT_PATH . '/Controller/Api/ItemController.php';
            // Optional actions can ship independently of a TeamPass release number.
            $leases = in_array('leaseAction', get_class_methods(ItemController::class), true);
            $body = ApiCapabilitiesModel::resolve($settings, $userData, $leases);
            $this->sendOutput(json_encode($body, JSON_THROW_ON_ERROR), ['Content-Type: application/json', $this->statusLine(200)]);
        } catch (Throwable $e) {
            error_log('[API] Capability discovery failed (' . get_class($e) . ')');
            $this->sendProblem(500, 'An internal error occurred. Please contact support.');
        }
    }

    public function refreshExtensionSettingsAction()
    {
        $request = symfonyRequest::createFromGlobals();
        $requestMethod = $request->getMethod();
        $strErrorDesc = $responseData = $strErrorHeader = '';

        if (in_array(strtoupper($requestMethod), ['GET', 'POST'], true)) {
            require API_ROOT_PATH . "/Model/MiscModel.php";
            $miscModel = new MiscModel();
            $extensionSettings = $miscModel->getBrowserExtensionSettings();
            if (!empty($extensionSettings)) {
                $responseData = json_encode($extensionSettings);
            } else {
                $strErrorDesc = 'Failed to retrieve browser extension settings';
                $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
            }

        } else {
            $strErrorDesc = 'Method not supported';
            $strErrorHeader = 'HTTP/1.1 405 Method Not Allowed';
            $arrErrorHeaders[] = 'Allow: GET, POST';
        }

        // send output
        if (empty($strErrorDesc) === true) {
            $this->sendOutput(
                $responseData,
                ['Content-Type: application/json', 'HTTP/1.1 200 OK']
            );
        } else {
            $this->sendProblemFromHeader($strErrorHeader, $strErrorDesc, $arrErrorHeaders ?? []);
        }
    }
}
