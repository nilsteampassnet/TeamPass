<?php
declare(strict_types=1);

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
 * @file      ItemControler.php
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

use Symfony\Component\HttpFoundation\Exception\JsonException as RequestJsonException;
use Symfony\Component\HttpFoundation\Request AS symfonyRequest;
use TeampassClasses\ConfigManager\ConfigManager;

require_once __DIR__ . '/../../Model/ItemAttachmentModel.php';
require_once __DIR__ . '/../../Model/ItemSummaryModel.php';

class ItemController extends BaseController
{
    private const INVALID_FIELD_TEXT = 'Custom field values must be valid UTF-8 text.';

    /** Reuse the router's settings for folder access and item hydration. */
    public function __construct(private readonly array $settings = [], private readonly bool $includeFavorite = false)
    {
    }

    /** Preserve every legacy response shape unless the authorized option was requested. */
    private function withFavoriteFlags(array $rows, array $user): array
    {
        return $this->includeFavorite ? UserFavoritesModel::withFlags($rows, (int) $user['id']) : $rows;
    }

    /** Manage a short-lived editor without opening the item or returning any content. */
    public function leaseAction(array $userData): void
    {
        $request = symfonyRequest::createFromGlobals();
        $method = $request->getMethod();
        if (!in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
            $this->sendProblem(405, 'Method not supported', ['Allow: POST, PUT, DELETE']);
            return;
        }
        $itemId = filter_var($request->query->all()['id'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 2147483647],
        ]);
        $needsToken = $method !== 'POST';
        if ($itemId === false || count($request->query->all()) !== 1
            || $needsToken !== isset($userData['item_lease_hash'])) {
            $this->sendProblem(400, 'Supply only id in the query and the lease header only for renewal or release.');
            return;
        }
        try {
            $result = ItemEditionModel::change($method, $itemId, $userData, $this->settings);
            if ($result['status'] !== 200) {
                $this->sendProblem($result['status'], $result['detail']);
                return;
            }
            $this->sendOutput(json_encode($result['body'], JSON_THROW_ON_ERROR), [
                'Content-Type: application/json', 'Cache-Control: no-store', 'HTTP/1.1 200 OK',
            ]);
        } catch (Throwable) {
            $this->sendProblem(500, 'The edit reservation could not be processed.');
        }
    }

    /** List readable item labels without disclosing or auditing item secrets. */
    public function summariesAction(array $userData): void
    {
        header('Cache-Control: no-store');
        $request = symfonyRequest::createFromGlobals();
        if ($request->getRealMethod() !== 'GET') {
            $this->sendProblem(405, 'Method not supported', ['Allow: GET']);
            return;
        }
        // A body filter would otherwise be silently dropped, widening the result.
        if (fread($request->getContent(true), 1) !== '') {
            $this->sendProblem(400, 'Supply filters in the query string only.');
            return;
        }
        try {
            $query = ItemSummaryModel::parseQuery((string) $request->server->get('QUERY_STRING', ''));
        } catch (InvalidArgumentException $e) {
            $this->sendProblem(400, $e->getMessage());
            return;
        }

        try {
            $page = (new ItemSummaryModel())->getSummaries($userData, $query, $this->settings);
            $this->sendOutput(json_encode($this->withFavoriteFlags($page['rows'], $userData), JSON_THROW_ON_ERROR), [
                'Content-Type: application/json',
                'X-Total-Count: ' . $page['total'],
            ]);
        } catch (Throwable $e) {
            self::logReadFailure(__METHOD__, $e);
            $this->sendProblem(500, 'Something went wrong. Please contact support.');
        }
    }

    /** List confirmed attachments or upload a single attachment on an existing item. */
    public function attachmentsAction(array $userData): void
    {
        header('Cache-Control: no-store');
        $request = symfonyRequest::createFromGlobals();
        $method = $request->getMethod();
        if (!in_array($method, ['GET', 'POST'], true)) {
            $this->sendProblem(405, 'Method not supported.', ['Allow: GET, POST']);
            return;
        }

        try {
            $settings = $this->attachmentSettings($userData, $method === 'POST' ? 'allowed_to_update' : 'allowed_to_read');
            $itemId = $this->attachmentQueryId($request, 'id');
            $model = new ItemAttachmentModel();
            $generation = $model->recoveryGeneration();
            header('X-TeamPass-Recovery-Generation: ' . $generation);
            if ($method === 'GET') {
                $files = $model->listForItem($itemId, (int) $userData['id'], $settings);
                $this->markApiFunctionalActivity($userData);
                $this->sendOutput(json_encode($files, JSON_THROW_ON_ERROR), ['Content-Type: application/json', $this->statusLine(200)]);
                return;
            }

            $expectedGeneration = $request->headers->get('X-TeamPass-Recovery-Generation');
            if (($expectedGeneration === null && $generation !== 'initial')
                || ($expectedGeneration !== null && !hash_equals($generation, $expectedGeneration))) {
                throw new ItemAttachmentApiRefusal(409, 'The vault was restored. Verify the current attachments before retrying.');
            }

            $key = $this->attachmentKey($request);
            $upload = $this->attachmentUpload($request);
            try {
                $result = $model->upload($itemId, $upload, $key, $userData, $settings, $generation);
            } finally {
                fclose($upload['stream']);
            }
            $requestPath = '/' . ltrim((string) parse_url($request->getRequestUri(), PHP_URL_PATH), '/');
            $location = preg_replace('~/attachments/?$~', '/attachment', $requestPath);
            $headers = ['Content-Type: application/json', $this->statusLine(201),
                'Location: ' . $location . '?id=' . $itemId . '&file_id=' . $result['id']];
            if ($result['replayed']) {
                $headers[] = 'Idempotency-Replayed: true';
            }
            unset($result['replayed']);
            $this->sendOutput(json_encode($result, JSON_THROW_ON_ERROR), $headers);
        } catch (Throwable $e) {
            $this->sendAttachmentFailure($e);
        }
    }

    /** Download or remove one confirmed attachment authorized through its parent item. */
    public function attachmentAction(array $userData): void
    {
        header('Cache-Control: no-store');
        $request = symfonyRequest::createFromGlobals();
        $method = $request->getRealMethod();
        if (!in_array($method, ['GET', 'DELETE'], true)) {
            $this->sendProblem(405, 'Method not supported.', ['Allow: GET, DELETE']);
            return;
        }

        $stream = null;
        try {
            $settings = $this->attachmentSettings($userData, $method === 'DELETE' ? 'allowed_to_update' : 'allowed_to_read');
            if ($method === 'DELETE') {
                $this->deleteAttachment($request, $userData, $settings);
                return;
            }
            $itemId = $this->attachmentQueryId($request, 'id');
            $fileId = $this->attachmentQueryId($request, 'file_id');
            $file = (new ItemAttachmentModel())->findForDownload($itemId, $fileId, (int) $userData['id'], $settings);
            $keys = [];
            if (itemAttachmentIsEncrypted($file)) {
                if (empty($file['share_key'])) {
                    throw new ItemAttachmentApiRefusal(403, 'The account does not hold a key for this attachment.');
                }
                $keys = get_user_keys(
                    (int) $userData['id'], (string) ($userData['key_tempo'] ?? ''),
                    isset($userData['jti']) ? (string) $userData['jti'] : null
                );
                if ($keys === null) {
                    throw new ItemAttachmentApiRefusal(401, 'Invalid session or user keys not found.');
                }
            }
            $stream = itemAttachmentOpen($file, $keys, $settings);
            $stat = fstat($stream);
            if ($stat === false) {
                throw new ItemAttachmentStorageException('Cannot determine attachment length');
            }
            $disposition = itemAttachmentContentDisposition(itemAttachmentDisplayName(
                (string) $file['name'], (string) $file['extension']
            ));
            $this->markApiFunctionalActivity($userData);
            $this->sendOutput('', [
                $this->statusLine(200), 'Content-Type: application/octet-stream',
                'Content-Length: ' . $stat['size'], 'Content-Disposition: ' . $disposition,
            ]);
            fpassthru($stream);
        } catch (Throwable $e) {
            if (!headers_sent()) {
                $this->sendAttachmentFailure($e);
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Read both IDs before PHP can collapse repeated parameters or normalize their names.
     *
     * @return int[] Item ID followed by attachment ID.
     * @phpstan-return array{int, int}
     */
    private function attachmentRemovalIds(string $query): array
    {
        $ids = [];
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            $field = explode('[', $name, 2)[0];
            if ($field !== 'id' && $field !== 'file_id') {
                continue;
            }
            $value = urldecode($parts[1] ?? '');
            $id = (int) $value;
            if ($name !== $field || isset($ids[$field]) || !ctype_digit($value) || $id < 1 || $id > 2147483647) {
                throw new ItemAttachmentApiRefusal(400, 'Supply each attachment identifier once as a positive decimal integer.');
            }
            $ids[$field] = $id;
        }
        if (!isset($ids['id'], $ids['file_id'])) {
            throw new ItemAttachmentApiRefusal(400, 'Both id and file_id are required.');
        }
        return [$ids['id'], $ids['file_id']];
    }

    /** Remove one confirmed attachment without accepting a request body. */
    private function deleteAttachment(symfonyRequest $request, array $userData, array $settings): void
    {
        [$itemId, $fileId] = $this->attachmentRemovalIds((string) $request->server->get('QUERY_STRING', ''));
        if ((int) $request->headers->get('Content-Length', '0') !== 0 || fgetc($request->getContent(true)) !== false) {
            throw new ItemAttachmentApiRefusal(400, 'Attachment removal does not accept a request body.');
        }
        $model = new ItemAttachmentModel();
        header('X-TeamPass-Recovery-Generation: ' . $model->recoveryGeneration());
        $generation = (string) $request->headers->get('X-TeamPass-Recovery-Generation', '');
        if (preg_match('/\A(?:initial|[0-9a-f]{32})\z/', $generation) !== 1) {
            throw new ItemAttachmentApiRefusal(400, 'A valid X-TeamPass-Recovery-Generation header is required.');
        }
        $result = $model->deleteAttachment($itemId, $fileId, $this->attachmentKey($request), $userData, $settings, $generation);
        $headers = ['Content-Type: application/json', $this->statusLine(200)];
        if ($result['replayed']) {
            $headers[] = 'Idempotency-Replayed: true';
        }
        unset($result['replayed']);
        $this->sendOutput(json_encode($result, JSON_THROW_ON_ERROR), $headers);
    }

    /** Both attachment writes require an explicit idempotency key. */
    private function attachmentKey(symfonyRequest $request): string
    {
        try {
            return ApiIdempotencyModel::validateKey((string) $request->headers->get('Idempotency-Key', ''));
        } catch (InvalidArgumentException $e) {
            throw new ItemAttachmentApiRefusal(400, $e->getMessage());
        }
    }

    /** Check the API-wide switch and the operation-specific account permission. */
    private function attachmentSettings(array $userData, string $permission): array
    {
        $settings = (new ConfigManager())->getAllSettings();
        if ((int) ($settings['api'] ?? 0) !== 1) {
            throw new ItemAttachmentApiRefusal(503, 'API usage is not allowed.');
        }
        if ((int) ($userData[$permission] ?? 0) !== 1) {
            throw new ItemAttachmentApiRefusal(403, 'Access denied: insufficient permissions for this action.');
        }
        return $settings;
    }

    /** Parse a required positive identifier from the URL only. */
    private function attachmentQueryId(symfonyRequest $request, string $field): int
    {
        $id = filter_var($request->query->all()[$field] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 2147483647],
        ]);
        if ($id === false) {
            throw new ItemAttachmentApiRefusal(400, 'A valid ' . $field . ' query parameter is required.');
        }
        return $id;
    }

    /**
     * Read the metadata of a single binary body. PHP's multipart parser may
     * collapse repeated scalar field names before the application sees them.
     *
     * @return array{stream: resource, name: string, length: int}
     */
    private function attachmentUpload(symfonyRequest $request): array
    {
        $contentType = explode(';', (string) $request->headers->get('Content-Type'), 2)[0];
        $encoding = strtolower(trim((string) $request->headers->get('Content-Encoding', 'identity')));
        if (strtolower(trim($contentType)) !== 'application/octet-stream' || $encoding !== 'identity') {
            throw new ItemAttachmentApiRefusal(415, 'An unencoded application/octet-stream body is required.');
        }
        $encodedName = (string) $request->headers->get('X-Attachment-Name', '');
        if (strlen($encodedName) > 765 || preg_match('/\A(?:[a-zA-Z0-9._~-]|%[0-9a-fA-F]{2})+\z/', $encodedName) !== 1) {
            throw new ItemAttachmentApiRefusal(400, 'A percent-encoded X-Attachment-Name header is required.');
        }

        $limit = itemAttachmentPhpUploadLimit();
        $contentLength = $request->headers->get('Content-Length');
        if ($contentLength === null || !ctype_digit($contentLength)) {
            throw new ItemAttachmentApiRefusal(400, 'A valid Content-Length header is required.');
        }
        $length = (int) $contentLength;
        if ($length > $limit) {
            throw new ItemAttachmentApiRefusal(413, 'Attachment exceeds the PHP upload limit.');
        }
        return ['stream' => $request->getContent(true), 'name' => rawurldecode($encodedName), 'length' => $length];
    }

    /** Return a safe problem response without logging filenames, contents or keys. */
    private function sendAttachmentFailure(Throwable $exception): void
    {
        if ($exception instanceof ItemAttachmentApiRefusal) {
            $headers = $exception->retryAfter === null ? [] : ['Retry-After: ' . max(1, $exception->retryAfter)];
            if ($exception->recoveryGeneration !== null) {
                $headers[] = 'X-TeamPass-Recovery-Generation: ' . $exception->recoveryGeneration;
            }
            $this->sendProblem($exception->getCode(), $exception->getMessage(), $headers);
            return;
        }
        error_log('[API] Item attachment operation failed (' . get_class($exception) . ')');
        $this->sendProblem(500, 'The attachment operation could not be completed.');
    }


    /**
     * Get user's private key from database
     *
     * Retrieves the user's private key by decrypting it from the database.
     * The AES key used for decryption (session_aes_key) is stored server-side in
     * teampass_api and is never transmitted in the JWT.
     *
     * @param array $userData User data from JWT token (must include id and key_tempo)
     * @return string|null Decrypted private key or null if not found/invalid session
     */
    private function getUserPrivateKey(array $userData): ?string
    {
        include_once API_ROOT_PATH . '/inc/jwt_utils.php';

        $userKeys = get_user_keys(
            (int) $userData['id'],
            (string) $userData['key_tempo'],
            isset($userData['jti']) ? (string) $userData['jti'] : null
        );

        if ($userKeys === null) {
            return null;
        }

        return $userKeys['private_key'];
    }

    /** A malformed JSON envelope cannot be validated as an item or custom field. */
    private function itemWriteParams(): array|string|null
    {
        try {
            return $this->getQueryStringParams();
        } catch (RequestJsonException) {
            $this->sendProblem(400, 'Invalid JSON request body.');
            return null;
        }
    }

    /**
     * Normalize the optional custom-fields payload.
     *
     * Accepts an array (JSON body) or a JSON-encoded string (form-data / query string)
     * and returns a clean list of [ 'id' => int, 'value' => string ] entries. Entries
     * without an 'id' are dropped.
     *
     * @param mixed $raw Raw fields input
     * @return array<int, array{id:int, value:string}>|null Null for invalid text
     */
    private function normalizeFields($raw): ?array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (in_array(json_last_error(), [JSON_ERROR_UTF8, JSON_ERROR_UTF16], true)) {
                return null;
            }
            $raw = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $field) {
            if (is_array($field) && isset($field['id'])) {
                // Form values can contain arbitrary bytes. Encryption would hide them
                // from the database's character set checks until the next API read.
                $value = $field['value'] ?? '';
                if (!is_scalar($value) || !mb_check_encoding((string) $value, 'UTF-8')) {
                    return null;
                }
                $out[] = [
                    'id' => (int) $field['id'],
                    'value' => (string) $value,
                ];
            }
        }

        return $out;
    }


    /**
     * Read and validate the optional Idempotency-Key request header.
     *
     * @param symfonyRequest $request Current request
     * @return string|null Validated key, null when the header is absent
     */
    private function getIdempotencyKey(symfonyRequest $request): ?string
    {
        if ($request->headers->has('Idempotency-Key') === false) {
            return null;
        }

        return ApiIdempotencyModel::validateKey((string) $request->headers->get('Idempotency-Key', ''));
    }


    /**
     * Build the complete functional create intent used for request fingerprinting.
     *
     * @param array<string, mixed> $params Normalized item parameters
     * @return array<string, mixed>
     */
    private function createIdempotencyIntent(array $params): array
    {
        $intent = [
            'folder_id' => (int) $params['folder_id'],
            'label' => (string) $params['label'],
            'login' => (string) $params['login'],
            'password' => (string) $params['password'],
            'email' => (string) $params['email'],
            'url' => (string) $params['url'],
            'description' => (string) $params['description'],
            'tags' => (string) $params['tags'],
            'totp' => (string) $params['totp'],
            'totp_algorithm' => (string) $params['totp_algorithm'],
            'totp_digits' => (int) $params['totp_digits'],
            'totp_period' => (int) $params['totp_period'],
            'fields' => $params['fields'],
            'icon' => (string) $params['icon'],
            'anyone_can_modify' => (int) $params['anyone_can_modify'],
        ];
        // Preserve existing idempotency fingerprints when the optional policy is absent.
        if (array_key_exists('renewal_period', $params)) {
            $intent['renewal_period'] = $params['renewal_period'];
        }
        // An empty restriction is no restriction: keep it out so legacy fingerprints still match.
        foreach (['restricted_to', 'restricted_to_roles'] as $restrictionField) {
            if (empty($params[$restrictionField]) === false) {
                $intent[$restrictionField] = $params[$restrictionField];
            }
        }
        return $intent;
    }


    /**
     * Parse the optional unsigned 32-bit item revision query parameter.
     *
     * @param array<string, mixed> $params Request parameters
     * @return int|null Parsed revision, null when omitted
     */
    private function parseOptionalRevision(array $params): ?int
    {
        if (array_key_exists('revision', $params) === false || $params['revision'] === '') {
            return null;
        }

        $rawRevision = $params['revision'];
        if (is_int($rawRevision)) {
            $revision = $rawRevision;
        } elseif (is_string($rawRevision) && preg_match('/^(0|[1-9][0-9]*)$/D', $rawRevision) === 1) {
            if (strlen($rawRevision) > 10) {
                throw new InvalidArgumentException('Revision must be an unsigned 32-bit integer.');
            }
            $revision = (int) $rawRevision;
        } else {
            throw new InvalidArgumentException('Revision must be an unsigned 32-bit integer.');
        }

        if ($revision < 0 || $revision > 4294967295) {
            throw new InvalidArgumentException('Revision must be an unsigned 32-bit integer.');
        }

        return $revision;
    }


    /**
     * Manage case inFolder - get items inside an array of folders
     *
     * @param array $userData
     */
    public function inFoldersAction(array $userData): void
    {
        $request = symfonyRequest::createFromGlobals();
        $requestMethod = $request->getMethod();
        $strErrorDesc = $responseData = $strErrorHeader = '';
        $arrErrorHeaders = [];
        $arrSuccessHeaders = [];

        // get parameters
        $arrQueryStringParams = $this->getQueryStringParams();

        if (strtoupper($requestMethod) === 'GET') {
            // Preserve the legacy 400 when no requested folder is in the router's list.
            $folderAccessModel = new FolderAccessModel();
            $folders = $arrQueryStringParams['folders'] ?? '';
            $requested = is_string($folders) ? explode(',', str_replace(['[', ']'], '', $folders)) : [];
            $foldersList = array_values(array_intersect(
                $folderAccessModel->normalizeFolderIds($userData['folders_list'] ?? ''),
                $requested
            ));
            if ($foldersList === []) {
                $this->sendProblem(400, 'Folders are mandatory');
                return;
            }

            // SQL LIMIT (hard cap at 500 to prevent resource exhaustion)
            $intLimit = isset($arrQueryStringParams['limit'])
                ? min(max(0, (int) $arrQueryStringParams['limit']), 500)
                : 0;
            // SQL OFFSET — pagination requires a LIMIT; default it when only offset is given
            $intOffset = isset($arrQueryStringParams['offset'])
                ? max(0, (int) $arrQueryStringParams['offset'])
                : 0;
            if ($intOffset > 0 && $intLimit === 0) {
                $intLimit = 50;
            }

            // send query
            try {
                $itemModel = new ItemModel();

                // Get user's private key from database
                $userPrivateKey = $this->getUserPrivateKey($userData);
                if ($userPrivateKey === null) {
                    $strErrorDesc = 'Invalid session or user keys not found';
                    $strErrorHeader = 'HTTP/1.1 401 Unauthorized';
                } else {
                    $scope = $folderAccessModel->getLiveItemReadScope($userData, $this->settings);
                    $sqlExtra = 'WHERE i.deleted_at IS NULL AND i.id_tree IN %li_requested' . $scope['sql'];
                    $sqlParams = [['requested' => $foldersList] + $scope['params']];
                    $arrItems = $itemModel->getItems(
                        $sqlExtra, $intLimit, $userPrivateKey, $userData['id'], false, $intOffset, $sqlParams, $this->settings
                    );
                    // Empty collection → 200 + [] (a 204 must not carry a body — RFC 9110)
                    $responseData = json_encode($this->withFavoriteFlags($arrItems, $userData));
                    $arrSuccessHeaders[] = 'X-Total-Count: ' . $itemModel->countItems($sqlExtra, $sqlParams, (int) $userData['id']);
                }
            } catch (Throwable $e) {
                self::logReadFailure(__METHOD__, $e);
                $strErrorDesc = 'Something went wrong. Please contact support.';
                $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
            }
        } else {
            $strErrorDesc = 'Method not supported';
            $strErrorHeader = 'HTTP/1.1 405 Method Not Allowed';
            $arrErrorHeaders[] = 'Allow: GET';
        }

        // send output
        if (empty($strErrorDesc) === true) {
            $this->sendOutput(
                $responseData,
                array_merge(['Content-Type: application/json', 'HTTP/1.1 200 OK'], $arrSuccessHeaders)
            );
        } else {
            $this->sendProblemFromHeader($strErrorHeader, $strErrorDesc, $arrErrorHeaders);
        }
    }
    //end InFoldersAction()

    private function checkNewItemData(array $arrQueryStringParams, array $userData): array
    {
        if (isset($arrQueryStringParams['label']) === true
            && isset($arrQueryStringParams['folder_id']) === true
            && isset($arrQueryStringParams['password']) === true
            && isset($arrQueryStringParams['login']) === true
            && isset($arrQueryStringParams['email']) === true
            && isset($arrQueryStringParams['url']) === true
            && isset($arrQueryStringParams['tags']) === true
            && isset($arrQueryStringParams['anyone_can_modify']) === true
        ) {
            $folderAccessModel = new FolderAccessModel();
            $folderId = (int) $arrQueryStringParams['folder_id'];

            if ($folderAccessModel->canUseFolder($userData, $folderId) === false) {
                return [
                    'error' => true,
                    'strErrorDesc' => 'User is not allowed in this folder',
                    'strErrorHeader' => 'HTTP/1.1 403 Forbidden',
                ];
            } elseif ($folderAccessModel->isFolderReadOnlyForUser($folderId, (int) ($userData['id'] ?? 0))) {
                return [
                    'error' => true,
                    'strErrorDesc' => 'Access denied: folder is read-only',
                    'strErrorHeader' => 'HTTP/1.1 403 Forbidden',
                ];
            } else if (empty($arrQueryStringParams['label']) === true) {
                return [
                    'error' => true,
                    'strErrorDesc' => 'Label is mandatory',
                    'strErrorHeader' => 'HTTP/1.1 400 Bad Request',
                ];
            } else {
                return [
                    'error' => false,
                ];
            }
        }

        return [
            'error' => true,
            'strErrorDesc' => 'All fields have to be provided even if empty (refer to documentation).',
            'strErrorHeader' => 'HTTP/1.1 400 Bad Request',
        ];
    }

    /**
     * Manage case Add
     *
     * @param array $userData User data from JWT token
     * @return void
     */
    public function createAction(array $userData)
    {
        $request = symfonyRequest::createFromGlobals();
        $requestMethod = $request->getMethod();
        $strErrorDesc = $strErrorHeader = $responseData = '';
        $arrErrorHeaders = [];
        $arrSuccessHeaders = [];
        $intSuccessStatus = 200;
        $idempotencyModel = null;
        $idempotencyReservation = null;

        if (strtoupper($requestMethod) === 'POST') {
            // Is user allowed to create a folder
            // We check if allowed_to_create
            if ((int) $userData['allowed_to_create'] !== 1) {
                $strErrorDesc = 'User is not allowed to create an item';
                $strErrorHeader = 'HTTP/1.1 403 Forbidden';
            } else {
                if (empty($userData['folders_list']) === false) {
                    $userData['folders_list'] = explode(',', $userData['folders_list']);
                } else {
                    $userData['folders_list'] = [];
                }
                $folderAccessModel = new FolderAccessModel();
                // folders_list is already filtered by index.php — normalize to int[] only
                $userData['folders_list'] = $folderAccessModel->normalizeFolderIds($userData['folders_list']);

                $arrQueryStringParams = $this->itemWriteParams();
                if ($arrQueryStringParams === null) {
                    return;
                }

                try {
                    $idempotencyKey = $this->getIdempotencyKey($request);
                } catch (InvalidArgumentException $exception) {
                    $idempotencyKey = null;
                    $strErrorDesc = $exception->getMessage();
                    $strErrorHeader = 'HTTP/1.1 400 Bad Request';
                }

                // Check that the parameters are indeed an array before using them
                if (empty($strErrorDesc) === true && is_array($arrQueryStringParams)) {
                    // check parameters
                    $arrCheck = $this->checkNewItemData($arrQueryStringParams, $userData);

                    if ($arrCheck['error'] === true) {
                        $strErrorDesc = $arrCheck['strErrorDesc'];
                        $strErrorHeader = $arrCheck['strErrorHeader'];
                    } else {
                        $fields = $this->normalizeFields($arrQueryStringParams['fields'] ?? []);
                        if ($fields === null) {
                            $this->sendProblem(422, self::INVALID_FIELD_TEXT);
                            return;
                        }
                        // Prepare array of item parameters
                        $arrItemParams = [
                            'folder_id' => (int) $arrQueryStringParams['folder_id'],
                            'label' => (string) $arrQueryStringParams['label'],
                            'password' => (string) $arrQueryStringParams['password'],
                            'description' => (string) ($arrQueryStringParams['description'] ?? ''),
                            'login' => (string) $arrQueryStringParams['login'],
                            'email' => (string) ($arrQueryStringParams['email'] ?? ''),
                            'url' => (string) ($arrQueryStringParams['url'] ?? ''),
                            'tags' => (string) ($arrQueryStringParams['tags'] ?? ''),
                            'anyone_can_modify' => (int) ($arrQueryStringParams['anyone_can_modify'] ?? 0),
                            'icon' => (string) ($arrQueryStringParams['icon'] ?? ''),
                            'id' => (int) $userData['id'],
                            'username' => (string) $userData['username'],
                            'totp' => (string) ($arrQueryStringParams['totp'] ?? ''),
                            'totp_algorithm' => (string) ($arrQueryStringParams['totp_algorithm'] ?? ITEM_TOTP_DEFAULT_ALGORITHM),
                            'totp_digits' => (int) ($arrQueryStringParams['totp_digits'] ?? ITEM_TOTP_DEFAULT_DIGITS),
                            'totp_period' => (int) ($arrQueryStringParams['totp_period'] ?? ITEM_TOTP_DEFAULT_PERIOD),
                            'fields' => $fields,
                        ];

                        if (array_key_exists('renewal_period', $arrQueryStringParams)) {
                            try {
                                $arrItemParams['renewal_period'] = renewalValidatePeriod($arrQueryStringParams['renewal_period']);
                            } catch (InvalidArgumentException $exception) {
                                $this->sendProblemFromHeader('HTTP/1.1 422 Unprocessable Entity', $exception->getMessage());
                                return;
                            }
                        }

                        // Optional item-level restriction. Malformed lists are refused here, before
                        // any idempotency reservation; rights and settings are checked by the model.
                        foreach (['restricted_to', 'restricted_to_roles'] as $restrictionField) {
                            try {
                                $arrItemParams[$restrictionField] = itemRestrictionNormalizeRequestedIds(
                                    $arrQueryStringParams[$restrictionField] ?? null,
                                    $restrictionField
                                );
                            } catch (InvalidArgumentException $exception) {
                                $this->sendProblemFromHeader('HTTP/1.1 422 Unprocessable Entity', $exception->getMessage());
                                return;
                            }
                        }

                        if ($idempotencyKey !== null) {
                            try {
                                $idempotencyModel = new ApiIdempotencyModel();
                                $decision = $idempotencyModel->reserve(
                                    (int) $userData['id'],
                                    ApiIdempotencyModel::OPERATION_ITEM_CREATE,
                                    $idempotencyKey,
                                    $this->createIdempotencyIntent($arrItemParams)
                                );

                                if ($decision['state'] === 'replay') {
                                    $responseData = json_encode($decision['response']);
                                    $intSuccessStatus = (int) $decision['http_status'];
                                    $arrSuccessHeaders[] = 'Idempotency-Replayed: true';
                                    $requestPath = (string) parse_url($request->getRequestUri(), PHP_URL_PATH);
                                    $arrSuccessHeaders[] = 'Location: '
                                        . preg_replace('/create$/', 'get', $requestPath)
                                        . '?id=' . (int) $decision['resource_id'];
                                } elseif ($decision['state'] === 'conflict') {
                                    $strErrorDesc = 'Idempotency-Key was already used with a different request.';
                                    $strErrorHeader = 'HTTP/1.1 409 Conflict';
                                } elseif ($decision['state'] === 'processing') {
                                    $strErrorDesc = 'A request with this Idempotency-Key is still processing.';
                                    $strErrorHeader = 'HTTP/1.1 409 Conflict';
                                    $arrErrorHeaders[] = 'Retry-After: ' . (int) ($decision['retry_after'] ?? 1);
                                } else {
                                    $idempotencyReservation = $decision;
                                }
                            } catch (Throwable $exception) {
                                error_log('[API] Unable to reserve item.create idempotency: ' . $exception->getMessage());
                                $strErrorDesc = 'An internal error occurred while preparing the item creation.';
                                $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
                            }
                        }

                        if (empty($strErrorDesc) === true && $responseData === '') {
                            // launch
                            $itemModel = new ItemModel();
                            $ret = $itemModel->addItem(
                                $arrItemParams,
                                $idempotencyModel,
                                $idempotencyReservation
                            );
                            if (($ret['error'] ?? false) === true) {
                                if ($idempotencyModel !== null && $idempotencyReservation !== null) {
                                    try {
                                        $idempotencyModel->releaseReservation($idempotencyReservation);
                                    } catch (Throwable $exception) {
                                        error_log('[API] Unable to release failed item.create idempotency: ' . $exception->getMessage());
                                    }
                                }
                                $strErrorDesc = (string) ($ret['error_message'] ?? 'Item creation failed');
                                $strErrorHeader = (string) ($ret['error_header'] ?? 'HTTP/1.1 422 Unprocessable Entity');
                            } else {
                                // 201 Created + Location of the new resource (path-absolute reference)
                                $responseData = json_encode($ret);
                                $intSuccessStatus = 201;
                                $requestPath = (string) parse_url($request->getRequestUri(), PHP_URL_PATH);
                                $arrSuccessHeaders[] = 'Location: '
                                    . preg_replace('/create$/', 'get', $requestPath)
                                    . '?id=' . (int) $ret['newId'];
                            }
                        }
                    }

                } elseif (empty($strErrorDesc) === true) {
                    $strErrorDesc = 'Data not consistent';
                    $strErrorHeader = 'HTTP/1.1 400 Bad Request';
                }
            }
        } else {
            $strErrorDesc = 'Method not supported';
            $strErrorHeader = 'HTTP/1.1 405 Method Not Allowed';
            $arrErrorHeaders[] = 'Allow: POST';
        }

        // send output
        if (empty($strErrorDesc) === true) {
            $this->sendOutput(
                $responseData,
                array_merge(['Content-Type: application/json', $this->statusLine($intSuccessStatus)], $arrSuccessHeaders)
            );
        } else {
            $this->sendProblemFromHeader($strErrorHeader, $strErrorDesc, $arrErrorHeaders);
        }
    }
    //end addAction()


    /**
     * Manage case get - get an item
     *
     * @param array $userData
     */
    public function getAction(array $userData): void
    {
        
        $request = symfonyRequest::createFromGlobals();
        $requestMethod = $request->getMethod();
        $strErrorDesc = '';
        $showItem = false;
        $sqlExtra = 'WHERE i.deleted_at IS NULL';
        $sqlLimit = 0;
        $sqlOffset = 0;
        $responseData = '';
        $strErrorHeader = '';
        $arrErrorHeaders = [];
        $arrSuccessHeaders = [];

        // get parameters
        $arrQueryStringParams = $this->getQueryStringParams();

        if (strtoupper($requestMethod) === 'GET') {
            if (isset($arrQueryStringParams['id']) === true) {
                if (!is_scalar($arrQueryStringParams['id'])) {
                    $this->sendProblem(400, 'Invalid item id');
                    return;
                }
                $sqlExtra .= ' AND i.id = %i_item';
                $filter = ['item' => (int) $arrQueryStringParams['id']];
                $showItem = true;
            } elseif (isset($arrQueryStringParams['label']) || isset($arrQueryStringParams['description'])) {
                $field = isset($arrQueryStringParams['label']) ? 'label' : 'description';
                if (!is_scalar($arrQueryStringParams[$field])) {
                    $this->sendProblem(400, 'Invalid item search filter');
                    return;
                }
                $term = (string) $arrQueryStringParams[$field];
                $like = (int) ($arrQueryStringParams['like'] ?? 0) === 1;
                $filter = ['term' => $like ? '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%' : $term];
                $sqlExtra .= ' AND i.' . $field . ($like ? ' LIKE' : ' =') . ' %s_term';
                $sqlLimit = isset($arrQueryStringParams['limit']) && (int) $arrQueryStringParams['limit'] > 0
                    ? min((int) $arrQueryStringParams['limit'], 500)
                    : 50;
                $sqlOffset = max(0, (int) ($arrQueryStringParams['offset'] ?? 0));
            } else {
                // Send error
                $this->sendProblem(400, 'Item id, label or description is mandatory');
                return;
            }

            // send query
            try {
                $itemModel = new ItemModel();

                // Get user's private key from database
                $userPrivateKey = $this->getUserPrivateKey($userData);
                if ($userPrivateKey === null) {
                    $strErrorDesc = 'Invalid session or user keys not found';
                    $strErrorHeader = 'HTTP/1.1 401 Unauthorized';
                } else {
                    $scope = (new FolderAccessModel())->getLiveItemReadScope($userData, $this->settings);
                    $sqlExtra .= $scope['sql'];
                    $sqlParams = [$filter + $scope['params']];
                    $arrItems = $itemModel->getItems(
                        $sqlExtra, $sqlLimit, $userPrivateKey, $userData['id'], $showItem, $sqlOffset, $sqlParams, $this->settings
                    );
                    $responseData = json_encode($this->withFavoriteFlags($arrItems, $userData));
                    // Pagination contract only applies to searches (a get-by-id is a single resource)
                    if ($showItem === false) {
                        $arrSuccessHeaders[] = 'X-Total-Count: ' . $itemModel->countItems($sqlExtra, $sqlParams, (int) $userData['id']);
                    }
                }
            } catch (Throwable $e) {
                self::logReadFailure(__METHOD__, $e);
                $strErrorDesc = 'Something went wrong. Please contact support.';
                $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
            }
        } else {
            $strErrorDesc = 'Method not supported';
            $strErrorHeader = 'HTTP/1.1 405 Method Not Allowed';
            $arrErrorHeaders[] = 'Allow: GET';
        }

        // send output
        if (empty($strErrorDesc) === true) {
            $this->sendOutput(
                $responseData,
                array_merge(['Content-Type: application/json', 'HTTP/1.1 200 OK'], $arrSuccessHeaders)
            );
        } else {
            $this->sendProblemFromHeader($strErrorHeader, $strErrorDesc, $arrErrorHeaders);
        }
    }
    //end getAction()

    /**
     * Changes to apply to a client cache since a given revision.
     *
     * Answers the question an offline client cannot answer on its own: which of my cached
     * items are stale, and which ones must I drop. Cursor based rather than offset based —
     * a change feed has no stable total to paginate over.
     *
     * @param array $userData
     *
     * @return void
     */
    public function changesAction(array $userData): void
    {
        $request = symfonyRequest::createFromGlobals();
        require_once __DIR__ . '/../../Model/ItemSummarySyncModel.php';
        try {
            $summary = itemSummarySyncQuery((string) $request->server->get('QUERY_STRING', ''));
        } catch (InvalidArgumentException $e) {
            header('Cache-Control: no-store');
            $this->sendProblem(400, $e->getMessage());
            return;
        }
        if ($summary !== null) {
            $this->summaryChanges($request, $userData, $summary);
            return;
        }

        if (strtoupper($request->getMethod()) !== 'GET') {
            $this->sendProblemFromHeader(
                'HTTP/1.1 405 Method Not Allowed',
                'Method not supported',
                ['Allow: GET']
            );
            return;
        }

        $arrQueryStringParams = $this->getQueryStringParams();

        if (array_key_exists('mode', $arrQueryStringParams)) {
            $this->sendProblem(400, 'Supply synchronization options in the query string only.');
            return;
        }
        if (isset($arrQueryStringParams['since']) === false) {
            $this->sendProblem(400, 'Parameter since is mandatory');
            return;
        }
        $since = max(0, (int) $arrQueryStringParams['since']);
        $clientGeneration = $arrQueryStringParams['generation'] ?? null;
        if ($clientGeneration !== null && (!is_string($clientGeneration)
            || preg_match('/^[a-f0-9]{32}$/D', $clientGeneration) !== 1)) {
            $this->sendProblem(400, 'Invalid synchronization generation');
            return;
        }
        $limit = itemRevisionNormalizeLimit(
            isset($arrQueryStringParams['limit']) ? (int) $arrQueryStringParams['limit'] : null
        );

        try {
            $itemModel = new ItemModel();

            $userPrivateKey = $this->getUserPrivateKey($userData);
            if ($userPrivateKey === null) {
                $this->sendProblemFromHeader(
                    'HTTP/1.1 401 Unauthorized',
                    'Invalid session or user keys not found'
                );
                return;
            }

            $bounds = $itemModel->getRevisionBounds();
            $syncSettings = (new ConfigManager())->getAllSettings();
            $generation = (string) ($syncSettings['recovery_generation'] ?? '');

            // A cursor of 0, or one older than the retained journal, cannot be served by a
            // delta: the client rebuilds its cache and adopts the cursor returned here.
            if (itemRevisionNeedsFullSync($since, $bounds['min'], $bounds['max'], $clientGeneration, $generation) === true) {
                $this->sendOutput(
                    json_encode([
                        'cursor' => $bounds['max'],
                        'has_more' => false,
                        'full_sync_required' => true,
                        'generation' => $generation,
                        'changed' => [],
                        'removed' => [],
                    ]),
                    ['Content-Type: application/json', 'HTTP/1.1 200 OK']
                );
                return;
            }

            // Same access rules as item/get, expressed on both the journal and the items.
            $folderAccessModel = new FolderAccessModel();
            $normalizedFolders = $folderAccessModel->normalizeFolderIds($userData['folders_list'] ?? '');
            $safeFolders = implode(',', $normalizedFolders) ?: '0';
            $safeRestricted = '';
            if (empty($userData['restricted_items_list']) === false) {
                $safeRestricted = implode(
                    ',',
                    array_filter(array_map('intval', explode(',', (string) $userData['restricted_items_list'])))
                );
            }

            // A caller with neither an accessible folder nor a restricted item has an
            // empty delta by definition. Returning early avoids relying on the '0'
            // sentinel, which is only inert against columns no row can hold.
            if ($normalizedFolders === [] && $safeRestricted === '') {
                $this->sendOutput(
                    json_encode([
                        'cursor' => $bounds['max'],
                        'has_more' => false,
                        'full_sync_required' => false,
                        'generation' => $generation,
                        'changed' => [],
                        'removed' => [],
                    ]),
                    ['Content-Type: application/json', 'HTTP/1.1 200 OK']
                );
                return;
            }

            // The journal is scoped on the folder the item was in *at change time* as well
            // as the one it came from: that is what surfaces an item leaving the caller's
            // folders, which its current row can no longer tell.
            // previous_folder_id is NOT NULL DEFAULT 0 and only written on a move, so it
            // must be constrained to a real folder — otherwise every non-move journal row
            // in the instance matches the sentinel and leaks through `removed`.
            $journalScopeSql = ' AND (r.folder_id IN (' . $safeFolders . ')'
                . ' OR (r.previous_folder_id > 0 AND r.previous_folder_id IN (' . $safeFolders . '))';
            if ($safeRestricted !== '') {
                $journalScopeSql .= ' OR r.item_id IN (' . $safeRestricted . ')';
            }
            $journalScopeSql .= ')';

            $itemVisibilitySql = ' AND (i.id_tree IN (' . $safeFolders . ')';
            if ($safeRestricted !== '') {
                $itemVisibilitySql .= ' OR i.id IN (' . $safeRestricted . ')';
            }
            $itemVisibilitySql .= ')' . $folderAccessModel->getItemFolderSqlConstraint('i.id_tree', (int) $userData['id']);
            // An item the caller has been restricted from is no longer visible to them. Applying
            // the predicate to the visibility clause — not only to the payload — is what makes the
            // delta report it as removed/out_of_scope, so an offline client drops its cached copy
            // instead of keeping a secret the server has stopped serving.
            $itemVisibilitySql .= $folderAccessModel->getItemRestrictionSqlConstraint('i', (int) $userData['id']);

            $changes = $itemModel->getItemChanges(
                $since,
                $limit,
                $journalScopeSql,
                $itemVisibilitySql,
                $userPrivateKey,
                (int) $userData['id']
            );

            $this->sendOutput(
                json_encode([
                    'cursor' => $changes['cursor'],
                    'has_more' => $changes['has_more'],
                    'full_sync_required' => false,
                    'generation' => $generation,
                    'changed' => $changes['changed'],
                    'removed' => $changes['removed'],
                ]),
                ['Content-Type: application/json', 'HTTP/1.1 200 OK']
            );
        } catch (Error | Exception $e) {
            error_log('ItemController::changesAction error: ' . $e->getMessage());
            $this->sendProblemFromHeader(
                'HTTP/1.1 500 Internal Server Error',
                'Something went wrong. Please contact support.'
            );
        }
    }
    //end changesAction()

    /** Keep catalogue requests separate from all session key loading and item hydration. */
    private function summaryChanges(symfonyRequest $request, array $userData, array $query): void
    {
        header('Cache-Control: no-store');
        if ($request->getRealMethod() !== 'GET') {
            $this->sendProblem(405, 'Method not supported', ['Allow: GET']);
            return;
        }
        if (fread($request->getContent(true), 1) !== '') {
            $this->sendProblem(400, 'Supply synchronization options in the query string only.');
            return;
        }
        try {
            $page = (new ItemSummarySyncModel())->page(
                $userData, $this->settings, $query['cursor'], $query['limit'], $query['scoped'] ?? false
            );
            $this->sendOutput(json_encode($page, JSON_THROW_ON_ERROR), ['Content-Type: application/json']);
        } catch (AccessScopeRefusal $e) {
            $this->sendProblem($e->getCode(), $e->getMessage());
        } catch (Throwable $e) {
            self::logReadFailure(__METHOD__, $e);
            $this->sendProblem(500, 'Something went wrong. Please contact support.');
        }
    }

    /**
     * Find items by URL
     * Searches for items matching a specific URL
     *
     * @param array $userData User data from JWT token
     * @return void
     */
    public function findByUrlAction(array $userData): void
    {
        $request = symfonyRequest::createFromGlobals();
        $requestMethod = $request->getMethod();
        $strErrorDesc = $responseData = $strErrorHeader = '';

        // Get parameters
        $arrQueryStringParams = $this->getQueryStringParams();

        if (strtoupper($requestMethod) === 'GET') {
            // The request parser has already decoded the query parameter.
            $searchUrl = $arrQueryStringParams['url'] ?? null;
            if (!is_string($searchUrl) || $searchUrl === '') {
                $this->sendProblem(400, 'URL parameter is mandatory');
                return;
            }

            // Prepare user's accessible folders
            /*if (empty($userData['folders_list']) === false) {
                $userData['folders_list'] = explode(',', $userData['folders_list']);
            } else {
                $userData['folders_list'] = [];
            }*/

            // Build SQL constraint for accessible folders — already filtered by index.php, normalize to strict integers
            $folderAccessModel = new FolderAccessModel();
            $safeFoldersFbu = implode(
                ',',
                $folderAccessModel->normalizeFolderIds($userData['folders_list'] ?? '')
            ) ?: '0';
            $sql_constraint = ' AND (i.id_tree IN (' . $safeFoldersFbu . ')';
            if (!empty($userData['restricted_items_list'])) {
                $safeRestrictedFbu = implode(',', array_filter(array_map('intval', explode(',', (string) $userData['restricted_items_list'])))) ?: '0';
                $sql_constraint .= ' OR i.id IN (' . $safeRestrictedFbu . ')';
            }
            $sql_constraint .= ')' . $folderAccessModel->getItemFolderSqlConstraint('i.id_tree', (int) $userData['id']);
            // This endpoint builds its own query instead of going through getItems(), so the
            // item-level restriction has to be applied here too.
            $sql_constraint .= $folderAccessModel->getItemRestrictionSqlConstraint('i', (int) $userData['id']);

            // Keep literal plus signs and percent escapes inside the URL intact.
            $likeUrl = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $searchUrl);

            try {
                // Get user's private key from database
                $userPrivateKey = $this->getUserPrivateKey($userData);
                if ($userPrivateKey === null) {
                    $strErrorDesc = 'Invalid session or user keys not found';
                    $strErrorHeader = 'HTTP/1.1 401 Unauthorized';
                } else {
                    // For the opt-in projection, enforce the complete summary scope too.
                    $params = ['url' => '%' . $likeUrl . '%'];
                    if ($this->includeFavorite) {
                        $scope = ItemSummaryModel::readScope($userData, $this->settings);
                        $sql_constraint = ' AND ' . $scope['sql'];
                        $params += $scope['params'];
                    }
                    $rows = DB::query(
                        "SELECT i.id, i.label, i.login, i.url, i.id_tree, i.favicon_url,
                                i.revision, i.revision_changed_at,
                                CASE WHEN o.enabled = 1 THEN 1 ELSE 0 END AS has_otp
                        FROM " . prefixTable('items') . " AS i
                        LEFT JOIN " . prefixTable('items_otp') . " AS o ON (o.item_id = i.id)
                        WHERE i.url LIKE %s_url" . $sql_constraint . "
                            AND i.deleted_at IS NULL
                        ORDER BY i.label ASC",
                        $params
                    );

                    // Fetch all sharekeys for matched items in a single query (avoids N+1)
                    $itemIds = array_column($rows, 'id');
                    $accessibleItemIds = [];
                    if (!empty($itemIds)) {
                        $shareKeyRows = DB::query(
                            'SELECT object_id FROM ' . prefixTable('sharekeys_items') . '
                            WHERE user_id = %i AND object_id IN %li',
                            $userData['id'],
                            $itemIds
                        );
                        foreach ($shareKeyRows as $sk) {
                            $accessibleItemIds[(int) $sk['object_id']] = true;
                        }
                    }

                    $ret = [];
                    foreach ($rows as $row) {
                        // Skip items for which the user has no sharekey
                        if (!isset($accessibleItemIds[(int) $row['id']])) {
                            continue;
                        }

                        $ret[] = [
                            'id' => (int) $row['id'],
                            'revision' => (int) $row['revision'],
                            'revision_changed_at' => $row['revision_changed_at'] === null
                                ? null
                                : (int) $row['revision_changed_at'],
                            'label' => $row['label'],
                            'login' => $row['login'],
                            'url' => $row['url'],
                            'folder_id' => (int) $row['id_tree'],
                            'has_otp' => (int) $row['has_otp'],
                            'favicon_url' => (string) $row['favicon_url'],
                        ];
                    }

                    // Empty collection → 200 + [] (a 204 must not carry a body — RFC 9110)
                    $responseData = json_encode($this->withFavoriteFlags($ret, $userData));
                    if (count($ret) > 0) {
                        $this->markApiFunctionalActivity($userData);
                    }
                }
            } catch (Throwable $e) {
                self::logReadFailure(__METHOD__, $e);
                $strErrorDesc = 'Something went wrong. Please contact support.';
                $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
            }
        } else {
            $strErrorDesc = 'Method not supported';
            $strErrorHeader = 'HTTP/1.1 405 Method Not Allowed';
            $arrErrorHeaders[] = 'Allow: GET';
        }

        // Send output
        if (empty($strErrorDesc) === true) {
            $this->sendOutput(
                $responseData,
                ['Content-Type: application/json', 'HTTP/1.1 200 OK']
            );
        } else {
            $this->sendProblemFromHeader($strErrorHeader, $strErrorDesc, $arrErrorHeaders ?? []);
        }
    }
    //end findByUrlAction()


    /**
     * Get OTP/TOTP code for an item
     * Retrieves the current 6-digit TOTP code for an item with OTP enabled
     *
     * @param array $userData User data from JWT token
     * @return void
     */
    public function getOtpAction(array $userData): void
    {
        $request = symfonyRequest::createFromGlobals();
        $requestMethod = $request->getMethod();
        $strErrorDesc = '';
        $responseData = '';
        $strErrorHeader = '';

        // get parameters
        $arrQueryStringParams = $this->getQueryStringParams();

        if (strtoupper($requestMethod) === 'GET') {
            // Check if item ID is provided
            if (!isset($arrQueryStringParams['id']) || empty($arrQueryStringParams['id'])) {
                $this->sendProblem(400, 'Item id is mandatory');
                return;
            }

            $itemId = (int) $arrQueryStringParams['id'];

            try {
                // Load config
                loadClasses('DB');

                // Load item basic info to check folder access
                // An item in the recycle bin is not found, as in item/get
                $itemInfo = DB::queryFirstRow(
                    'SELECT id_tree FROM ' . prefixTable('items') . '
                    WHERE id = %i AND inactif = 0 AND (deleted_at IS NULL OR deleted_at = 0)',
                    $itemId
                );

                if (DB::count() === 0) {
                    $strErrorDesc = 'Item not found';
                    $strErrorHeader = 'HTTP/1.1 404 Not Found';
                } else {
                    $folderAccessModel = new FolderAccessModel();
                    $hasAccess = $folderAccessModel->canAccessItemInFolder(
                        $userData,
                        (int) $itemInfo['id_tree'],
                        $itemId
                    );

                    if (!$hasAccess) {
                        $strErrorDesc = 'Access denied to this item';
                        $strErrorHeader = 'HTTP/1.1 403 Forbidden';
                    } elseif ($folderAccessModel->satisfiesItemRestriction($itemId, (int) $userData['id']) === false) {
                        // The item was narrowed to a subset of users/roles the caller is not in.
                        // Same denial the web applies before releasing a TOTP code.
                        $strErrorDesc = 'Access denied to this item';
                        $strErrorHeader = 'HTTP/1.1 403 Forbidden';
                    } else {
                        // Load OTP data
                        $otpData = DB::queryFirstRow(
                            'SELECT secret, enabled, algorithm, digits, period
                            FROM ' . prefixTable('items_otp') . '
                            WHERE item_id = %i',
                            $itemId
                        );

                        if (DB::count() === 0) {
                            $strErrorDesc = 'OTP not configured for this item';
                            $strErrorHeader = 'HTTP/1.1 404 Not Found';
                        } elseif ((int) $otpData['enabled'] !== 1) {
                            $strErrorDesc = 'OTP is not enabled for this item';
                            $strErrorHeader = 'HTTP/1.1 403 Forbidden';
                        } else {
                            // Decrypt the secret
                            $decryptedSecret = cryption(
                                $otpData['secret'],
                                '',
                                'decrypt'
                            );

                            if (isset($decryptedSecret['string']) && !empty($decryptedSecret['string'])) {
                                // Generate OTP code using OTPHP library
                                try {
                                    $otp = createItemTotp(
                                        $decryptedSecret['string'],
                                        (string) ($otpData['algorithm'] ?? ITEM_TOTP_DEFAULT_ALGORITHM),
                                        (int) ($otpData['digits'] ?? ITEM_TOTP_DEFAULT_DIGITS),
                                        (int) ($otpData['period'] ?? ITEM_TOTP_DEFAULT_PERIOD)
                                    );
                                    $otpCode = $otp->now();
                                    $otpExpiresIn = $otp->expiresIn();

                                    $responseData = json_encode([
                                        'otp_code' => $otpCode,
                                        'expires_in' => $otpExpiresIn,
                                        'item_id' => $itemId,
                                        'algorithm' => $otp->getDigest(),
                                        'digits' => $otp->getDigits(),
                                        'period' => $otp->getPeriod(),
                                    ]);
                                    $this->markApiFunctionalActivity($userData);
                                } catch (\Throwable $e) {
                                    $strErrorDesc = 'Failed to generate OTP code: ' . $e->getMessage();
                                    $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
                                }
                            } else {
                                $strErrorDesc = 'Failed to decrypt OTP secret';
                                $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
                            }
                        }
                    }
                }
            } catch (\Error $e) {
                error_log('ItemController error: ' . $e->getMessage());
                $strErrorDesc = 'Something went wrong. Please contact support.';
                $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
            }
        } else {
            $strErrorDesc = 'Method not supported';
            $strErrorHeader = 'HTTP/1.1 405 Method Not Allowed';
            $arrErrorHeaders[] = 'Allow: GET';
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
    //end getOtpAction()


    /**
     * Get all unique tags from the database
     *
     * @param array $userData User data from JWT token
     * @return void
     */
    public function allTagsAction(array $userData): void
    {
        $request = symfonyRequest::createFromGlobals();
        $requestMethod = $request->getMethod();
        $strErrorDesc = '';
        $responseData = '';
        $strErrorHeader = '';

        if (strtoupper($requestMethod) === 'GET') {
            try {
                // Tags are item metadata and inherit the item's authorization: the endpoint is
                // documented as returning the tags accessible to the caller, but it used to
                // SELECT DISTINCT over the whole table and disclosed the tags of every folder in
                // the instance. Scope it exactly like the item reads — accessible folders, no
                // foreign personal tree, and the item-level restriction.
                // The legacy 'restricted_items_list' claim is deliberately not honoured here: it
                // is an additive grant that AuthModel has kept empty since the folders list moved
                // to the writableFolders endpoint, so it would only add dead SQL.
                $folderAccessModel = new FolderAccessModel();
                $safeFolders = implode(
                    ',',
                    $folderAccessModel->normalizeFolderIds($userData['folders_list'] ?? '')
                ) ?: '0';

                $rows = DB::query(
                    'SELECT DISTINCT t.tag
                    FROM ' . prefixTable('tags') . ' AS t
                    INNER JOIN ' . prefixTable('items') . ' AS i ON (i.id = t.item_id)
                    WHERE i.deleted_at IS NULL
                    AND i.id_tree IN (' . $safeFolders . ')'
                    . $folderAccessModel->getItemFolderSqlConstraint('i.id_tree', (int) $userData['id'])
                    . $folderAccessModel->getItemRestrictionSqlConstraint('i', (int) $userData['id'])
                    . ' ORDER BY t.tag ASC'
                );

                $tags = array_column($rows, 'tag');
                $responseData = json_encode($tags);
            } catch (\Error $e) {
                error_log('ItemController error: ' . $e->getMessage());
                $strErrorDesc = 'Something went wrong. Please contact support.';
                $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
            }
        } else {
            $strErrorDesc = 'Method not supported';
            $strErrorHeader = 'HTTP/1.1 405 Method Not Allowed';
            $arrErrorHeaders[] = 'Allow: GET';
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
    //end allTagsAction()


    /**
     * Update an existing item
     * Updates an item based upon provided parameters and item ID
     *
     * @param array $userData User data from JWT token
     * @return void
     */
    public function updateAction(array $userData): void
    {
        $request = symfonyRequest::createFromGlobals();
        $requestMethod = $request->getMethod();
        $strErrorDesc = $strErrorHeader = $responseData = '';

        if (strtoupper($requestMethod) === 'PUT') {
            // Check if user is allowed to update items
            if ((int) $userData['allowed_to_update'] !== 1) {
                $strErrorDesc = 'User is not allowed to update items';
                $strErrorHeader = 'HTTP/1.1 403 Forbidden';
            } else {
                // Prepare user's accessible folders
                if (empty($userData['folders_list']) === false) {
                    $userData['folders_list'] = explode(',', $userData['folders_list']);
                } else {
                    $userData['folders_list'] = [];
                }
                $folderAccessModel = new FolderAccessModel();
                // folders_list is already filtered by index.php — normalize to int[] only
                $userData['folders_list'] = $folderAccessModel->normalizeFolderIds($userData['folders_list']);

                $arrQueryStringParams = $this->itemWriteParams();
                if ($arrQueryStringParams === null) {
                    return;
                }

                // Check that the parameters are indeed an array before using them
                if (is_array($arrQueryStringParams)) {
                    // Check if item ID is provided
                    if (!isset($arrQueryStringParams['id']) || empty($arrQueryStringParams['id'])) {
                        $strErrorDesc = 'Item ID is mandatory';
                        $strErrorHeader = 'HTTP/1.1 400 Bad Request';
                    } else {
                        $itemId = (int) $arrQueryStringParams['id'];

                        try {
                            // Load item info to check access rights
                            $itemInfo = DB::queryFirstRow(
                                'SELECT id, id_tree, label FROM ' . prefixTable('items') . ' WHERE id = %i',
                                $itemId
                            );

                            if (DB::count() === 0) {
                                $strErrorDesc = 'Item not found';
                                $strErrorHeader = 'HTTP/1.1 404 Not Found';
                            } else {
                                $hasAccess = $folderAccessModel->canAccessItemInFolder(
                                    $userData,
                                    (int) $itemInfo['id_tree'],
                                    $itemId
                                );

                                if (!$hasAccess) {
                                    $strErrorDesc = 'Access denied to this item';
                                    $strErrorHeader = 'HTTP/1.1 403 Forbidden';
                                } elseif ($folderAccessModel->satisfiesItemRestriction($itemId, (int) $userData['id']) === false) {
                                    // Narrowed to a subset of users/roles the caller is not in.
                                    // The web refuses the whole update_item handler in that case;
                                    // without this the API let an excluded user overwrite the
                                    // secret, and the sharekey fan-out then handed them the new
                                    // value (GHSA-gxc6-rgv6-wx99).
                                    $strErrorDesc = 'Access denied to this item';
                                    $strErrorHeader = 'HTTP/1.1 403 Forbidden';
                                } elseif ($folderAccessModel->canEditInFolder((int) $itemInfo['id_tree'], (int) $userData['id']) === false) {
                                    // Blocks R (read-only) as well as NE / NDNE (no edit)
                                    $strErrorDesc = 'Access denied: you are not allowed to edit items in this folder';
                                    $strErrorHeader = 'HTTP/1.1 403 Forbidden';
                                } else {
                                    // Validate at least one field to update is provided
                                    $updateableFields = [
                                        'label',
                                        'password',
                                        'description',
                                        'login',
                                        'email',
                                        'url',
                                        'tags',
                                        'anyone_can_modify',
                                        'renewal_period',
                                        'icon',
                                        'folder_id',
                                        'totp',
                                        'totp_algorithm',
                                        'totp_digits',
                                        'totp_period',
                                        'fields',
                                        'restricted_to',
                                        'restricted_to_roles',
                                    ];
                                    $hasUpdateField = false;
                                    foreach ($updateableFields as $field) {
                                        if (isset($arrQueryStringParams[$field])) {
                                            $hasUpdateField = true;
                                            break;
                                        }
                                    }

                                    if (!$hasUpdateField) {
                                        $strErrorDesc = 'At least one supported field to update must be provided.';
                                        $strErrorHeader = 'HTTP/1.1 400 Bad Request';
                                    } else {
                                        // Normalize custom fields payload (accepts JSON array or JSON-encoded string)
                                        if (isset($arrQueryStringParams['fields'])) {
                                            $arrQueryStringParams['fields'] = $this->normalizeFields($arrQueryStringParams['fields']);
                                            if ($arrQueryStringParams['fields'] === null) {
                                                $this->sendProblem(422, self::INVALID_FIELD_TEXT);
                                                return;
                                            }
                                        }
                                        // Get user's private key for password encryption/decryption
                                        $userPrivateKey = $this->getUserPrivateKey($userData);
                                        if ($userPrivateKey === null) {
                                            $strErrorDesc = 'Invalid session or user keys not found';
                                            $strErrorHeader = 'HTTP/1.1 401 Unauthorized';
                                        } else {
                                            // Update the item
                                            $itemModel = new ItemModel();
                                            $ret = $itemModel->updateItem(
                                                $itemId,
                                                $arrQueryStringParams,
                                                $userData,
                                                $userPrivateKey
                                            );

                                            if ($ret['error'] === true) {
                                                $strErrorDesc = $ret['error_message'];
                                                $strErrorHeader = $ret['error_header'];
                                            } else {
                                                $responseData = json_encode($ret);
                                            }
                                        }
                                    }
                                }
                            }
                        } catch (Error $e) {
                            error_log('[API] ItemController error: ' . $e->getMessage());
                            $strErrorDesc = 'An internal error occurred. Please contact support.';
                            $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
                        }
                    }
                } else {
                    $strErrorDesc = 'Data not consistent';
                    $strErrorHeader = 'HTTP/1.1 400 Bad Request';
                }
            }
        } else {
            $strErrorDesc = 'Method not supported';
            $strErrorHeader = 'HTTP/1.1 405 Method Not Allowed';
            $arrErrorHeaders[] = 'Allow: PUT';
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
    //end updateAction()


    /**
     * Delete an existing item
     * Updates an item based upon provided parameters and item ID
     *
     * @param array $userData User data from JWT token
     * @return void
     */
    public function deleteAction(array $userData): void
    {
        $request = symfonyRequest::createFromGlobals();
        $requestMethod = $request->getMethod();
        $strErrorDesc = $strErrorHeader = $responseData = '';
        $arrErrorHeaders = [];
        $arrSuccessHeaders = [];
        $idempotencyModel = null;
        $idempotencyReservation = null;

        if (strtoupper($requestMethod) === 'DELETE') {
            // Check if user is allowed to delete items
            if ((int) $userData['allowed_to_delete'] !== 1) {
                $strErrorDesc = 'User is not allowed to delete items';
                $strErrorHeader = 'HTTP/1.1 403 Forbidden';
            } else {
                // Get parameters
                $arrQueryStringParams = $this->getQueryStringParams();

                // Check that the parameters are indeed an array before using them
                if (is_array($arrQueryStringParams)) {
                    try {
                        $idempotencyKey = $this->getIdempotencyKey($request);
                        $expectedRevision = $this->parseOptionalRevision($arrQueryStringParams);
                    } catch (InvalidArgumentException $exception) {
                        $idempotencyKey = null;
                        $expectedRevision = null;
                        $strErrorDesc = $exception->getMessage();
                        $strErrorHeader = 'HTTP/1.1 400 Bad Request';
                    }

                    // Check if item ID is provided
                    if (empty($strErrorDesc) === true
                        && (!isset($arrQueryStringParams['id']) || empty($arrQueryStringParams['id']))
                    ) {
                        $strErrorDesc = 'Item ID is mandatory';
                        $strErrorHeader = 'HTTP/1.1 400 Bad Request';
                    } elseif (empty($strErrorDesc) === true) {
                        $itemId = (int) $arrQueryStringParams['id'];

                        try {
                            // Load item info to check access rights
                            $itemInfo = DB::queryFirstRow(
                                'SELECT id, id_tree, label FROM ' . prefixTable('items') . ' WHERE id = %i',
                                $itemId
                            );

                            if (DB::count() === 0) {
                                $strErrorDesc = 'Item not found';
                                $strErrorHeader = 'HTTP/1.1 404 Not Found';
                            } else {
                                $folderAccessModel = new FolderAccessModel();
                                $hasAccess = $folderAccessModel->canAccessItemInFolder(
                                    $userData,
                                    (int) $itemInfo['id_tree'],
                                    $itemId
                                );

                                if (!$hasAccess) {
                                    $strErrorDesc = 'Access denied to this item';
                                    $strErrorHeader = 'HTTP/1.1 403 Forbidden';
                                } elseif ($folderAccessModel->satisfiesItemRestriction($itemId, (int) $userData['id']) === false) {
                                    // Same denial the web applies through getCurrentAccessRights().
                                    // Checked before the idempotency reservation, so a refused
                                    // delete never consumes the caller's key.
                                    $strErrorDesc = 'Access denied to this item';
                                    $strErrorHeader = 'HTTP/1.1 403 Forbidden';
                                } elseif ($folderAccessModel->canDeleteInFolder((int) $itemInfo['id_tree'], (int) $userData['id']) === false) {
                                    // Blocks R (read-only) as well as ND / NDNE (no delete)
                                    $strErrorDesc = 'Access denied: you are not allowed to delete items in this folder';
                                    $strErrorHeader = 'HTTP/1.1 403 Forbidden';
                                } else {
                                    if ($idempotencyKey !== null) {
                                        try {
                                            $idempotencyModel = new ApiIdempotencyModel();
                                            $decision = $idempotencyModel->reserve(
                                                (int) $userData['id'],
                                                ApiIdempotencyModel::OPERATION_ITEM_DELETE,
                                                $idempotencyKey,
                                                [
                                                    'item_id' => $itemId,
                                                    'revision' => $expectedRevision,
                                                ]
                                            );

                                            if ($decision['state'] === 'replay') {
                                                $responseData = json_encode($decision['response']);
                                                $arrSuccessHeaders[] = 'Idempotency-Replayed: true';
                                            } elseif ($decision['state'] === 'conflict') {
                                                $strErrorDesc = 'Idempotency-Key was already used with a different request.';
                                                $strErrorHeader = 'HTTP/1.1 409 Conflict';
                                            } elseif ($decision['state'] === 'processing') {
                                                $strErrorDesc = 'A request with this Idempotency-Key is still processing.';
                                                $strErrorHeader = 'HTTP/1.1 409 Conflict';
                                                $arrErrorHeaders[] = 'Retry-After: ' . (int) ($decision['retry_after'] ?? 1);
                                            } else {
                                                $idempotencyReservation = $decision;
                                            }
                                        } catch (Throwable $exception) {
                                            error_log('[API] Unable to reserve item.delete idempotency: ' . $exception->getMessage());
                                            $strErrorDesc = 'An internal error occurred while preparing the item deletion.';
                                            $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
                                        }
                                    }

                                    if (empty($strErrorDesc) === true && $responseData === '') {
                                        // delete the item
                                        $itemModel = new ItemModel();
                                        $ret = $itemModel->deleteItem(
                                            $itemId,
                                            $userData,
                                            $expectedRevision,
                                            $idempotencyModel,
                                            $idempotencyReservation
                                        );

                                        if ($ret['error'] === true) {
                                            if ($idempotencyModel !== null && $idempotencyReservation !== null) {
                                                try {
                                                    $idempotencyModel->releaseReservation($idempotencyReservation);
                                                } catch (Throwable $exception) {
                                                    error_log('[API] Unable to release failed item.delete idempotency: ' . $exception->getMessage());
                                                }
                                            }
                                            $strErrorDesc = $ret['error_message'];
                                            $strErrorHeader = $ret['error_header'];
                                        } else {
                                            $responseData = json_encode($ret);
                                        }
                                    }
                                }
                            }
                        } catch (Throwable $e) {
                            error_log('[API] ItemController error: ' . $e->getMessage());
                            $strErrorDesc = 'An internal error occurred. Please contact support.';
                            $strErrorHeader = 'HTTP/1.1 500 Internal Server Error';
                        }
                    }
                } else {
                    $strErrorDesc = 'Data not consistent';
                    $strErrorHeader = 'HTTP/1.1 400 Bad Request';
                }
            }
        } else {
            $strErrorDesc = 'Method not supported';
            $strErrorHeader = 'HTTP/1.1 405 Method Not Allowed';
            $arrErrorHeaders[] = 'Allow: DELETE';
        }

        // send output
        if (empty($strErrorDesc) === true) {
            $this->sendOutput(
                $responseData,
                array_merge(['Content-Type: application/json', 'HTTP/1.1 200 OK'], $arrSuccessHeaders)
            );
        } else {
            $this->sendProblemFromHeader($strErrorHeader, $strErrorDesc, $arrErrorHeaders);
        }
    }
    //end deleteAction()


}
