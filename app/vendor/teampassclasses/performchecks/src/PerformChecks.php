<?php

namespace TeampassClasses\PerformChecks;
Use DB;

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 * 
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 * 
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * 
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * 
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * @file      PerformChecks.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\SessionManager\SessionManager;

class PerformChecks
{
    private $postType;
    private $sessionVar;
    /**
     * Construct the class.
     *
     * @param string|array $postType
     * @param array $sessionVar
     */
    public function __construct($postType, $sessionVar = null)
    {
        $this->postType = (string) $postType['type'];
        $this->sessionVar = is_null($sessionVar) === true ? [] : $sessionVar;
    }

    /**
     * Columns that tell an account several people share from the others: the same list as
     * TP_WEB_SESSION_USER_COLUMNS, kept here so that the class needs no other file to check a session.
     */
    private const SHARED_ACCOUNT_COLUMNS = 'allow_concurrent_sessions, admin, gestionnaire, can_manage_all_users, can_manage_lapr, read_only';

    /**
     * Does the key of this session still open the account?
     *
     * users.key_tempo is that key for an account one person uses at a time. An account several
     * people share is looked up in the web sessions registry (web_sessions.functions.php).
     *
     * @param array<string,mixed>|null $userData key_tempo and the columns of SHARED_ACCOUNT_COLUMNS
     * @return bool
     */
    private function sessionKeyMatches(?array $userData): bool
    {
        $sessionKey = (string) ($this->sessionVar['user_key'] ?? '');
        if ((int) ($userData['allow_concurrent_sessions'] ?? 0) === 1) {
            return \tpWebSessionKeyMatches((int) $this->sessionVar['user_id'], $sessionKey, (array) $userData);
        }

        return empty($userData['key_tempo']) === false && $userData['key_tempo'] === $sessionKey;
    }

    /**
     * Checks if session variables are the expected one
     *
     * @return bool
     */
    public function checkSession(): bool
    {
        // Check if session is valid
        if (count($this->sessionVar) > 0) {
            // Get session object to check session duration
            $session = SessionManager::getSession();

            // Check if session has expired based on user-session_duration
            // This prevents AJAX requests from working with expired sessions
            if ($session->has('user-session_duration') &&
                $session->get('user-session_duration') !== null &&
                !empty($session->get('user-session_duration')) &&
                $session->get('user-session_duration') < time()) {
                return false; // Session has expired
            }

            // if user is not logged in
            if (isset($this->sessionVar['login']) === true && is_null($this->sessionVar['login']) === false && empty($this->sessionVar['login']) === false) {
                return $this->initialLogin();
            }
            /**
             * Enforce DB-driven session validity (supports real "kick" from admin tools).
             * If user's DB session markers are cleared/expired (key_tempo/session_end),
             * invalidate PHP session immediately.
             */
            if (
                isset($this->sessionVar['user_id'], $this->sessionVar['user_key']) === true
                && empty($this->sessionVar['user_id']) === false
                && empty($this->sessionVar['user_key']) === false
            ) {
                $userData = DB::queryfirstrow(
                    'SELECT key_tempo, session_end, deleted_at, ' . self::SHARED_ACCOUNT_COLUMNS . ' FROM ' . prefixTable('users') . ' WHERE id = %i',
                    (int) $this->sessionVar['user_id']
                );
                // Read before any other query: DB::count() tells about the last one only
                $userFound = DB::count() > 0;

                if (
                    $userFound === false
                    || (isset($userData['deleted_at']) && $userData['deleted_at'] !== null)
                    || $this->sessionKeyMatches($userData) === false
                    || empty($userData['session_end']) === true
                    || (int) $userData['session_end'] < time()
                ) {
                    // Kill the Symfony/PHP session => user is really kicked out
                    $session->invalidate();
                    return false;
                }
            }
            // Other cases. An anonymous request carries both keys with a null value, and isset()
            // is false for null: test the key's presence, or the empty identity passes unchecked
            // (GHSA-988j-pf6f-2m2r).
            if (array_key_exists('user_id', $this->sessionVar) === true && empty($this->sessionVar['user_id']) === true) {
                return false;
            }
            if (array_key_exists('user_key', $this->sessionVar) === true && empty($this->sessionVar['user_key']) === true) {
                return false;
            }
        }

        return true;
    }

    /**
     * Handle the case
     *
     * @return string
     */
    public function caseHandler(): string
    {
        switch ($this->postType) {
            case 'checkSessionExists':
                return $this->checkUserSessionExists();
        }
        return false;
    }

    /**
     * Check if user's session exists.
     *
     * @return string
     */
    function checkUserSessionExists(): string
    {
        // Case permit to check if SESSION is still valid        
        $session = SessionManager::getSession();

        if (null !== $session->get('key')) {
            return json_encode([
                'status' => true,
            ]);
        }

        // In case that no session is available
        // Force the page to be reloaded and attach the CSRFP info
        // Load CSRFP
        $csrfp_array = __DIR__ . '/../includes/libraries/csrfp/libs/csrfp.config.php';

        // Send back CSRFP info
        return $csrfp_array['CSRFP_TOKEN'] . ';' . filter_input(INPUT_POST, $csrfp_array['CSRFP_TOKEN'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
    }

    /**
     * Is this an initial login?
     *
     * @return bool
     */
    public function initialLogin(): bool
    {
        if (empty($this->sessionVar['user_id']) === true && empty($this->sessionVar['login']) === false && substr($_SERVER['SCRIPT_NAME'], strrpos($_SERVER['SCRIPT_NAME'], '/')+1) === 'identify.php') {
            // Check if user exists in DB
            DB::queryfirstrow(
                'SELECT id FROM ' . prefixTable('users') . ' WHERE login = %s',
                $this->sessionVar['login']
            );
            if (DB::count() > 0 || isset($this->sessionVar['sso']) === true) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks if user is allowed to open the page.
     *
     * @param string $pageVisited Page visited
     *
     * @return bool
     */
    function userAccessPage($pageVisited): bool
    {
        // Should we start?
        if (empty($pageVisited) === true) {
            return false;
        }

        // The identity comes from the session only, never from the request: an anonymous caller
        // is always refused. A former REQUEST_URI "index.php" substring test let any handler be
        // opened anonymously by appending "?index.php" to its URL (GHSA-988j-pf6f-2m2r).
        if (empty($this->sessionVar['user_id']) === true || empty($this->sessionVar['user_key']) === true) {
            return false;
        }
        
        // Definition
        $pagesRights = array(
            'user' => array(
                'home', 'items', 'search', 'kb', 'favourites', 'suggestion', 'profile', 'import', 'export', 'offline', 'dashboard',
                'utilities.renewal',
            ),
            'manager' => array(
                'home', 'items', 'search', 'kb', 'favourites', 'suggestion', 'folders', 'roles', 'utilities', 'users', 'profile',
                'import', 'export', 'offline', 'process',
                'utilities.deletion', 'utilities.database', 'utilities.logs', 'tasks', 'reviews',
            ),
            'human_resources' => array(
                'home', 'items', 'search', 'kb', 'favourites', 'suggestion', 'folders', 'roles', 'utilities', 'users', 'profile',
                'import', 'export', 'offline', 'process',
                'utilities.deletion', 'utilities.database', 'utilities.logs', 'tasks', 'reviews',
            ),
            'admin' => array(
                'home', 'items', 'search', 'kb', 'favourites', 'suggestion', 'folders', 'manage_roles', 'manage_folders',
                'import', 'export', 'offline', 'process',
                'manage_views', 'manage_users', 'manage_settings', 'manage_main',
                'admin', 'profile', 'mfa', 'api', 'backups', 'emails', 'emails_templates', 'ldap', 'special',
                'statistics', 'reports', 'reviews', 'fields', 'options', 'views', 'roles', 'folders', 'users', 'utilities',
                'utilities.deletion', 'utilities.database', 'utilities.logs', 'utilities.health', 'tasks', 'uploads', 'oauth', 'tools',
                'admin_lapr'
            ),
        );

        // LAPR pages accessible to non-admin users holding the can_manage_lapr flag
        // (admin_lapr stays admin-only). The module toggle itself is enforced by
        // laprCheckPermission() in the handlers.
        $laprFlagPages = array('lapr_endpoints', 'lapr_accounts', 'lapr_policies');
        
        // Convert to array
        $pageVisited = (is_array(json_decode($pageVisited, true)) === true) ? json_decode($pageVisited, true) : [$pageVisited];
        
        // load user's data
        $data = DB::queryfirstrow(
            'SELECT id, login, key_tempo, deleted_at, ' . self::SHARED_ACCOUNT_COLUMNS . ' FROM ' . prefixTable('users') . ' WHERE id = %i',
            $this->sessionVar['user_id']
        );

        // check if user has been deleted
        if (isset($data['deleted_at']) && $data['deleted_at'] !== null) {
            return false;
        }

        // check if user exists and tempo key is coherant
        if (empty($data['login']) === true || $this->sessionKeyMatches($data) === false) {
            return false;
        }

        // check if user has been deleted
        if ($data['deleted_at'] !== null) {
            return false;
        }

        // Renewal lists readable items; administrative folder visibility is not item access.
        // Deny it before the common user-page fallback, which also applies to administrators.
        if ((int) $data['admin'] === 1 && in_array('utilities.renewal', $pageVisited, true)) {
            return false;
        }

        if (
            ((int) $data['admin'] === 1 && $this->isValueInArray($pageVisited, $pagesRights['admin']) === true)
            ||
            (((int) $data['gestionnaire'] === 1 || (int) $data['can_manage_all_users'] === 1)
            && ($this->isValueInArray($pageVisited, array_merge($pagesRights['manager'], $pagesRights['human_resources'])) === true))
            ||
            ($this->isValueInArray($pageVisited, $pagesRights['user']) === true)
            ||
            ((int) $data['admin'] !== 1
            && (int) ($data['can_manage_lapr'] ?? 0) === 1
            && $this->isValueInArray($pageVisited, $laprFlagPages) === true)
        ) {
            return true;
        }
        return false;
    }

    /**
     * Permits to check if at least one input is in array.
     *
     * @param array $pages Input
     * @param array $table Checked against this array
     *
     * @return bool
     */
    private function isValueInArray($pages, $table): bool
    {
        foreach ($pages as $page) {
            if (in_array($page, $table) === true) {
                return true;
            }
        }

        return false;
    }
}
