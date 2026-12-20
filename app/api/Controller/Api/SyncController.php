<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use Symfony\Component\HttpFoundation\Request AS symfonyRequest;

require_once __DIR__ . '/../../Model/AccessScopeModel.php';

final class SyncController extends BaseController
{
    /** GET /sync/state reports folder and policy changes without opening the vault. */
    public function stateAction(array $user): void
    {
        $request = symfonyRequest::createFromGlobals();
        if ($request->getRealMethod() !== 'GET') {
            $this->sendProblem(405, 'Method not supported', ['Allow: GET']);
            return;
        }
        if (fread($request->getContent(true), 1) !== '') {
            $this->sendProblem(400, 'Supply synchronization options in the query string only.');
            return;
        }
        try {
            $query = accessScopeQuery((string) $request->server->get('QUERY_STRING', ''));
        } catch (InvalidArgumentException $e) {
            $this->sendProblem(400, $e->getMessage());
            return;
        }
        try {
            $state = (new AccessScopeModel())->state($user, $query);
            $this->sendOutput(json_encode($state, JSON_THROW_ON_ERROR), ['Content-Type: application/json']);
        } catch (AccessScopeRefusal $e) {
            $this->sendProblem($e->getCode(), $e->getMessage());
        } catch (Throwable $e) {
            error_log('TeamPass synchronization state failed (' . get_class($e) . ')');
            $this->sendProblem(500, 'Could not read synchronization state.');
        }
    }
}
