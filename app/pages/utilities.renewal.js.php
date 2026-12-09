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
 * @file      utilities.renewal.js.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */



use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;

// Load functions
require_once __DIR__.'/../sources/main.functions.php';

// init
loadClasses();
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

if ($session->get('key') === null) {
    die('Hacking attempt...');
}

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
if ($checkUserAccess->checkSession() === false
    || $checkUserAccess->userAccessPage('utilities.renewal') === false
) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

?>


<script type='text/javascript'>
    //<![CDATA[


    // Init
    var oTable;

    // Prepare tooltips
    $('.infotip').tooltip();

    // Configure the picker before DataTables makes its first request.
    $('#renewal-date').datepicker({
        format: '<?php echo str_replace(['Y', 'M'], ['yyyy', 'mm'], $SETTINGS['date_format']); ?>',
        todayHighlight: true,
        todayBtn: true,
        language: '<?php echo $session->get('user-language_code'); ?>'
    });

    oTable = $('#table-renewal').DataTable({
        'retrieve': true,
        'orderCellsTop': true,
        'fixedHeader': true,
        'paging': true,
        'pagingType': 'simple_numbers',
        'searching': true,
        'dom': "<'row renewal-table-controls align-items-center'<'col-md-6'l><'col-md-6'f>>" +
            "<'renewal-table-shell table-responsive'tr>" +
            "<'row renewal-table-footer align-items-center'<'col-md-6'i><'col-md-6'p>>",
        'order': [
            [1, 'asc']
        ],
        'info': true,
        'processing': true,
        'serverSide': true,
        'responsive': true,
        // Reopen on all deadlines in chronological order, without stale saved filters.
        'stateSave': false,
        'autoWidth': false,
        'ajax': {
            url: '<?php echo $SETTINGS['cpassman_url']; ?>/sources/expired.datatables.php',
            type: 'POST',
            data: function(data) {
                var selectedDate = $('#renewal-date').datepicker("getDate");

                if (selectedDate instanceof Date) {
                    data.dateCriteria = selectedDate.valueOf();
                }
            }
        },
        'language': {
            'url': '<?php echo $SETTINGS['cpassman_url']; ?>/includes/language/datatables.<?php echo $session->get('user-language'); ?>.txt'
        },
        'preDrawCallback': function() {
            toastr.remove();
            toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fas fa-circle-notch fa-spin fa-2x"></i>');
        },
        'drawCallback': function() {
            toastr.remove();
            $('.infotip').tooltip();
        },
        'columns': [{
                'width': '40%',
                className: 'dt-body-left'
            },
            {
                'width': '20%',
                className: 'dt-body-center'
            },
            {
                className: 'dt-body-left'
            }
        ]
    });


    $('#renewal-date').on('changeDate', function() {
        oTable.ajax.reload();
    });


    $('#clear-renewal-date').on('click', function() {
        $('#renewal-date').datepicker('clearDates').val('');
        oTable.ajax.reload();
    });


    //]]>
</script>
