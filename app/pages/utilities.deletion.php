<?php

declare(strict_types=1);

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
 * @file      utilities.deletion.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\NestedTree\NestedTree;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;

// Load functions
$mainFunctionsPath = __DIR__ . '/../sources/main.functions.php';
if (file_exists($mainFunctionsPath) === false) {
    // Fallback when file is located in includes/libraries
    $mainFunctionsPath = __DIR__ . '/../../sources/main.functions.php';
}
require_once $mainFunctionsPath;

// init
loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Do checks
$checkUserAccess = new PerformChecks(
    dataSanitizer(
        [
            'type' => htmlspecialchars($request->request->get('type', ''), ENT_QUOTES, 'UTF-8'),
        ],
        [
            'type' => 'trim|escape',
        ],
    ),
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
// Handle the case
echo $checkUserAccess->caseHandler();
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('utilities.deletion') === false) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

// Define Timezone
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

// Set header properties
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

// --------------------------------- //

// The recycled bin page is granted to managers too, but the deleted knowledge base entries are
// an administrator only maintenance area (see kb.queries.php). Do not display that block to
// anybody else, otherwise the page queries an action it is not allowed to run.
$kbEnabled = isset($SETTINGS['enable_kb']) === true && (int) $SETTINGS['enable_kb'] === 1
    && (int) $session->get('user-admin') === 1;
$sections = [
    'folders' => ['deleted_folders', ['label', 'deleted_date', 'recycled_bin_deleted_by']],
    'items' => ['deleted_items', ['label', 'folder', 'deleted_date', 'recycled_bin_deleted_by']],
];
if ($kbEnabled === true) {
    $sections['kbs'] = ['kb_deleted_entries', ['label', 'category', 'deleted_date', 'recycled_bin_deleted_by']];
}
$escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>

<style>
    #recycled-bin-lists {
        container: recycled-bin / inline-size;
    }

    #recycled-bin-lists col[data-column="deleted_date"] {
        width: 23%;
    }

    #recycled-bin-lists col[data-column="recycled_bin_deleted_by"] {
        width: 17%;
    }

    #recycled-bin-lists col[data-column="category"] {
        width: 24%;
    }

    /* Switch to fixed widths as each column reaches its desktop size. */
    @container recycled-bin (min-width: 44rem) {
        #recycled-bin-lists col[data-column="deleted_date"] {
            width: 10rem;
        }
    }

    @container recycled-bin (min-width: 71rem) {
        #recycled-bin-lists col[data-column="category"] {
            width: 17rem;
        }
    }

    @container recycled-bin (min-width: 83rem) {
        #recycled-bin-lists col[data-column="recycled_bin_deleted_by"] {
            width: 14rem;
        }
    }
</style>

<!-- Content Header (Page header) -->
<div class="content-header">
    <div class="container-fluid">
        <div class="row mb-2">
            <div class="col-sm-6">
                <h1 class="m-0 text-dark">
                    <i class="fas fa-trash-alt mr-2" aria-hidden="true"></i><?php echo $escape($lang->get('recycled_bin')); ?>
                </h1>
            </div><!-- /.col -->
        </div><!-- /.row -->
    </div><!-- /.container-fluid -->
</div>
<!-- /.content-header -->

<section class="content">
    <div class="container-fluid">
        <div class="row">
            <div class="col-md-12">
                <div class="card" id="recycled-bin">
                    <div class="card-header p-2 d-flex flex-wrap align-items-center">
                        <label class="mb-0 mx-2 py-1 font-weight-normal" for="recycled-bin-select-all">
                            <input type="checkbox" id="recycled-bin-select-all" class="mr-1" disabled>
                            <?php echo $escape($lang->get('select_all')); ?>
                        </label>
                        <button type="button" class="btn btn-primary btn-sm m-1" data-bin-action="restore" disabled>
                            <i class="fas fa-undo-alt mr-2" aria-hidden="true"></i><?php echo $escape($lang->get('restore')); ?>
                        </button>
                        <button type="button" class="btn btn-outline-danger btn-sm m-1" data-bin-action="delete" disabled>
                            <i class="far fa-trash-alt mr-2" aria-hidden="true"></i><?php echo $escape($lang->get('recycled_bin_delete_permanently')); ?>
                        </button>
                        <button type="button" class="btn btn-default btn-sm m-1" data-bin-action="refresh" disabled>
                            <i class="fas fa-sync-alt mr-2" aria-hidden="true"></i><?php echo $escape($lang->get('refresh')); ?>
                        </button>
                    </div>

                    <section class="card-body border-bottom" id="recycled-bin-confirm" aria-labelledby="recycled-bin-confirm-title" hidden>
                        <h2 class="h5" id="recycled-bin-confirm-title"></h2>
                        <p id="recycled-bin-confirm-message" class="mb-2"></p>
                        <p class="mb-2">
                            <?php echo $escape($lang->get('number_of_selected_objects')); ?>
                            <strong id="recycled-bin-selected-count"></strong>
                        </p>
                        <div class="d-flex flex-wrap align-items-center">
                            <button type="button" class="btn btn-default btn-sm mr-2 my-1" data-bin-action="cancel"><?php echo $escape($lang->get('cancel')); ?></button>
                            <button type="button" class="btn btn-sm mr-2 my-1" data-bin-action="submit"></button>
                            <button type="button" class="btn btn-link btn-sm my-1" data-bin-action="preview" aria-controls="recycled-bin-lists"></button>
                            <span id="recycled-bin-operation-status" class="ml-2 text-muted" role="status"></span>
                        </div>
                    </section>

                    <div class="card-body" id="recycled-bin-lists">
                        <?php foreach ($sections as $sectionId => [$title, $columns]) {
                            $sectionId = $escape($sectionId);
                            ?>
                        <section class="card card-outline card-info mb-3" id="recycled-<?php echo $sectionId; ?>" aria-labelledby="recycled-title-<?php echo $sectionId; ?>">
                            <header class="card-header px-3 py-2 d-flex align-items-center">
                                <h2 class="h5 mb-0" id="recycled-title-<?php echo $sectionId; ?>"><?php echo $escape($lang->get($title)); ?></h2>
                                <span class="badge badge-secondary ml-2" data-bin-count hidden></span>
                            </header>
                            <p class="px-3 py-2 mb-0 text-muted" role="status" data-bin-status>
                                <?php echo $escape($lang->get('loading_data')); ?>
                            </p>
                            <div class="table-responsive" data-bin-table hidden>
                                <table class="table table-sm table-striped mb-0" aria-labelledby="recycled-title-<?php echo $sectionId; ?>">
                                    <colgroup>
                                        <col style="width: 2.25rem;">
                                        <?php foreach ($columns as $column) { ?>
                                        <col data-column="<?php echo $escape($column); ?>">
                                        <?php } ?>
                                    </colgroup>
                                    <thead>
                                        <tr>
                                            <th scope="col" class="pl-3">
                                                <span class="sr-only"><?php echo $escape($lang->get('recycled_bin_selection')); ?></span>
                                            </th>
                                            <?php foreach ($columns as $column) {
                                                $columnClass = $column === 'deleted_date' ? 'text-break text-right pr-2' : 'text-break';
                                                ?>
                                            <th scope="col" class="<?php echo $escape($columnClass); ?>">
                                                <?php echo $escape($lang->get($column)); ?>
                                            </th>
                                            <?php } ?>
                                        </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </section>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
