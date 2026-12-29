<?php

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 *
 * Central FastRoute-based dispatcher for all API endpoints.
 *
 * Usage in index.php:
 *   \Bdus\Router::dispatch();
 *   // $this merges URL vars + request body into $_GET / $_POST / $_REQUEST
 *   // and sets $_GET['obj'] / $_GET['method'] so App::route() works unchanged.
 *
 * Web server: bdus-api/.htaccess sends every unknown path to index.php and closes
 * projects/, cache/ and logs/. The rewrite alone is not a safe configuration.
 */

namespace Bdus;

use FastRoute\RouteCollector;
use function FastRoute\simpleDispatcher;

class Router
{
    /**
     * Minimum privilege required to access each route.
     *
     * Values: 'none' | 'read' | 'edit' | 'admin'
     *
     *   none  — public; no authentication required (login, public info)
     *   read  — any authenticated principal (JWT user or API key with privilege ≤ 30)
     *   edit  — write operations (API key privilege ≤ 25)
     *   admin — administrative operations (API key privilege ≤ 10)
     *
     * The key format is 'ctrl::method' matching the pairs defined in the route
     * collector below.  Any route NOT listed here defaults to 'admin' (safest).
     *
     * This map is the single source of truth for route access control and will
     * also serve as the foundation for OpenAPI spec generation.
     */
    public const ROUTE_PRIVILEGE = [
        // ── Public / no-auth ────────────────────────────────────────────────
        'Bdus\\Controllers\\Login::listApps'     => 'none',
        'Bdus\\Controllers\\Login::auth'         => 'none',
        'Bdus\\Controllers\\Login::refresh'      => 'none',
        'Bdus\\Controllers\\Login::out'          => 'none',
        'Bdus\\Controllers\\Login::register'              => 'none',
        'Bdus\\Controllers\\Login::requestPasswordReset'  => 'none',
        'Bdus\\Controllers\\Login::confirmPasswordReset'  => 'none',
        'Bdus\\Controllers\\Info::getInfo'       => 'none',
        'Bdus\\Controllers\\NewApp::getStatus'   => 'none',
        'Bdus\\Controllers\\NewApp::create'      => 'none',
        'Bdus\\Controllers\\OAuth::redirect'     => 'none',
        'Bdus\\Controllers\\OAuth::callback'     => 'none',
        'Bdus\\Controllers\\OAuth::link'         => 'none',
        'Bdus\\Controllers\\OAuth::register'     => 'none',
        'Bdus\\Controllers\\Upgrade::status'     => 'none',
        'Bdus\\Controllers\\Upgrade::runMajor'   => 'none',

        // ── Upgrade (minor) — admin only ─────────────────────────────────────
        'Bdus\\Controllers\\Upgrade::runMinor'   => 'admin',

        // ── Read — any authenticated principal ───────────────────────────────
        'Bdus\\Controllers\\Home::listTables'                      => 'read',
        'Bdus\\Controllers\\Info::getAppInfo'                      => 'read',
        'Bdus\\Controllers\\Record::getRecord'                     => 'read',
        'Bdus\\Controllers\\Record::getRecords'                    => 'read',
        'Bdus\\Controllers\\Record::exportRecords'                 => 'read',
        'Bdus\\Controllers\\Record::getTemplates'                  => 'read',
        'Bdus\\Controllers\\Record::getFieldOptions'               => 'read',
        'Bdus\\Controllers\\Record::checkUnique'                   => 'read',
        'Bdus\\Controllers\\Record::searchLinkCandidates'          => 'read',
        'Bdus\\Controllers\\Record::getRsMatrix'                   => 'read',
        'Bdus\\Controllers\\Record::getDeletedRecords'             => 'read',
        'Bdus\\Controllers\\Record::getVersions'                   => 'read',
        'Bdus\\Controllers\\Record::getVersionDiff'                => 'read',
        'Bdus\\Controllers\\Search::getAdvancedConfig'             => 'read',
        'Bdus\\Controllers\\Search::getUsedValues'                 => 'read',
        'Bdus\\Controllers\\Chart::listCharts'                     => 'read',
        'Bdus\\Controllers\\Chart::getData'                        => 'read',
        'Bdus\\Controllers\\AssemblageAnalysis::listAnalyses'      => 'read',
        'Bdus\\Controllers\\AssemblageAnalysis::getSources'        => 'read',
        'Bdus\\Controllers\\AssemblageAnalysis::getTableMeta'      => 'read',
        'Bdus\\Controllers\\AssemblageAnalysis::getData'           => 'read',
        'Bdus\\Controllers\\SavedQueries::listQueries'            => 'read',
        'Bdus\\Controllers\\MyHistory::getHistory'                 => 'read',
        'Bdus\\Controllers\\FrontpageEditor::getWelcome'          => 'read',
        'Bdus\\Controllers\\Widget::listWidgets'                   => 'read',
        'Bdus\\Controllers\\Widget::serveWidget'                   => 'read',
        'Bdus\\Controllers\\Geoface::getGeoJson'                   => 'read',
        'Bdus\\Controllers\\Vocabularies::list'                    => 'read',
        'Bdus\\Controllers\\Vocabularies::usages'                  => 'read',
        'Bdus\\Controllers\\Chrono::timeline'                      => 'read',
        'Bdus\\Controllers\\Chrono::related'                       => 'read',
        // MCP endpoint: any principal that may read; each tool then checks the table,
        // the row and, for the tools that change data, the application's MCP switches.
        'Bdus\\Controllers\\Mcp::handle'                           => 'read',

        // ── Edit — write operations ──────────────────────────────────────────
        'Bdus\\Controllers\\Record::duplicateRecord'               => 'edit',
        'Bdus\\Controllers\\Record::saveRecord'                    => 'edit',
        'Bdus\\Controllers\\Record::erase'                         => 'edit',
        'Bdus\\Controllers\\Record::erasePlugins'                  => 'edit',
        'Bdus\\Controllers\\Record::filesBeforeDelete'            => 'edit',
        'Bdus\\Controllers\\Record::checkPluginsBeforeDelete'      => 'edit',
        'Bdus\\Controllers\\Record::restoreVersion'                => 'admin',
        'Bdus\\Controllers\\Record::uploadFile'                    => 'edit',
        'Bdus\\Controllers\\Record::linkFile'                      => 'edit',
        'Bdus\\Controllers\\Record::deleteFile'                    => 'edit',
        'Bdus\\Controllers\\Record::unlinkFile'                    => 'edit',
        'Bdus\\Controllers\\File::getFiles'                        => 'read',
        'Bdus\\Controllers\\File::download'                        => 'read',
        'Bdus\\Controllers\\File::updateFile'                      => 'edit',
        'Bdus\\Controllers\\File::replaceFile'                     => 'edit',
        'Bdus\\Controllers\\File::transformFile'                   => 'edit',
        'Bdus\\Controllers\\File::sortFiles'                       => 'edit',
        // Derived (resized) images: public like the originals served from files/.
        'Bdus\\Controllers\\File::serveDerived'                    => 'none',
        'Bdus\\Controllers\\Record::addRs'                         => 'edit',
        'Bdus\\Controllers\\Record::deleteRs'                      => 'edit',
        'Bdus\\Controllers\\Record::addManualLink'                 => 'edit',
        'Bdus\\Controllers\\Record::deleteManualLink'              => 'edit',
        'Bdus\\Controllers\\Chart::saveChart'                      => 'edit',
        'Bdus\\Controllers\\Chart::updateChart'                    => 'edit',
        'Bdus\\Controllers\\Chart::shareChart'                     => 'edit',
        'Bdus\\Controllers\\Chart::unshareChart'                   => 'edit',
        'Bdus\\Controllers\\Chart::deleteChart'                    => 'edit',
        'Bdus\\Controllers\\AssemblageAnalysis::save'              => 'edit',
        'Bdus\\Controllers\\AssemblageAnalysis::update'            => 'edit',
        'Bdus\\Controllers\\AssemblageAnalysis::share'             => 'edit',
        'Bdus\\Controllers\\AssemblageAnalysis::unshare'           => 'edit',
        'Bdus\\Controllers\\AssemblageAnalysis::delete'            => 'edit',
        'Bdus\\Controllers\\SavedQueries::saveQuery'              => 'edit',
        'Bdus\\Controllers\\SavedQueries::shareQuery'             => 'edit',
        'Bdus\\Controllers\\SavedQueries::unshareQuery'           => 'edit',
        'Bdus\\Controllers\\SavedQueries::deleteQuery'            => 'edit',
        'Bdus\\Controllers\\Geoface::saveNew'                      => 'edit',
        'Bdus\\Controllers\\Geoface::updateGeometry'               => 'edit',
        'Bdus\\Controllers\\Geoface::saveColorField'               => 'edit',
        'Bdus\\Controllers\\Geoface::eraseGeometry'                => 'edit',
        'Bdus\\Controllers\\Upload::chunk'                         => 'edit',
        'Bdus\\Controllers\\Import::getTableFields'                => 'edit',
        'Bdus\\Controllers\\Import::previewFile'                   => 'edit',
        'Bdus\\Controllers\\Import::previewPhotos'                 => 'edit',
        'Bdus\\Controllers\\Import::importData'                    => 'edit',
        'Bdus\\Controllers\\Import::importGeoJson'                 => 'edit',
        'Bdus\\Controllers\\Import::importPhotos'                  => 'edit',

        // ── Admin (privilege ≤ 10) — user management and operational tasks ───
        'Bdus\\Controllers\\Home::getMigrations'                   => 'admin',
        'Bdus\\Controllers\\User::showList'                        => 'admin',
        'Bdus\\Controllers\\User::showUserForm'                    => 'admin',
        'Bdus\\Controllers\\User::saveUserData'                    => 'admin',
        'Bdus\\Controllers\\User::deleteOne'                       => 'admin',
        'Bdus\\Controllers\\User::revokeToken'                    => 'admin',
        'Bdus\\Controllers\\LevelMigration::moveUser'             => 'admin',
        'Bdus\\Controllers\\LevelMigration::restoreUser'          => 'admin',
        'Bdus\\Controllers\\LevelMigration::moveKey'              => 'admin',
        'Bdus\\Controllers\\LevelMigration::restoreKey'           => 'admin',
        'Bdus\\Controllers\\LevelMigration::moveAll'              => 'admin',
        'Bdus\\Controllers\\ConfirmAdminPwd::check_pwd'      => 'admin',
        'Bdus\\Controllers\\Backup::listBackups'                   => 'edit',
        'Bdus\\Controllers\\Backup::doBackup'                      => 'edit',
        'Bdus\\Controllers\\Backup::deleteBackup'                  => 'admin',
        'Bdus\\Controllers\\Backup::restoreBackup'                 => 'admin',
        'Bdus\\Controllers\\Backup::downloadBackup'                => 'admin',
        'Bdus\\Controllers\\Debug::getLogs'                        => 'admin',
        'Bdus\\Controllers\\Debug::purgeLogs'                      => 'admin',
        // Read-only for everyone (see Vocabularies::list/usages above); only an
        // admin may modify the vocabulary set itself.
        'Bdus\\Controllers\\Vocabularies::add'                     => 'admin',
        'Bdus\\Controllers\\Vocabularies::sort'                    => 'admin',
        'Bdus\\Controllers\\Vocabularies::edit'                    => 'admin',
        'Bdus\\Controllers\\Vocabularies::erase'                   => 'admin',
        'Bdus\\Controllers\\Api::listKeys'                         => 'admin',
        'Bdus\\Controllers\\Api::createKey'                        => 'admin',
        'Bdus\\Controllers\\Api::revokeKey'                        => 'admin',
        'Bdus\\Controllers\\Api::deleteKey'                        => 'admin',
        'Bdus\\Controllers\\Api::editKey'                          => 'admin',
        'Bdus\\Controllers\\Api::disableKey'                       => 'admin',
        'Bdus\\Controllers\\Api::enableKey'                        => 'admin',
        'Bdus\\Controllers\\DbActions::listAvailable'              => 'admin',
        'Bdus\\Controllers\\DbActions::previewAction'              => 'admin',
        'Bdus\\Controllers\\DbActions::runAction'                  => 'admin',
        'Bdus\\Controllers\\DbActions::listLog'                    => 'admin',
        'Bdus\\Controllers\\DbActions::listRegistrations'          => 'super_admin',
        'Bdus\\Controllers\\DbActions::listFunctions'              => 'super_admin',
        'Bdus\\Controllers\\DbActions::createRegistration'         => 'super_admin',
        'Bdus\\Controllers\\DbActions::updateRegistration'         => 'super_admin',
        'Bdus\\Controllers\\DbActions::deleteRegistration'         => 'super_admin',
        'Bdus\\Controllers\\McpPrompts::listPrompts'               => 'super_admin',
        'Bdus\\Controllers\\McpPrompts::createPrompt'              => 'super_admin',
        'Bdus\\Controllers\\McpPrompts::updatePrompt'              => 'super_admin',
        'Bdus\\Controllers\\McpPrompts::deletePrompt'              => 'super_admin',
        'Bdus\\Controllers\\McpPrompts::reorderPrompts'            => 'super_admin',

        // ── Dashboard: every principal that may enter; Dashboard\Blocks decides who edits what ──
        'Bdus\\Controllers\\Dashboard::getDashboard'                          => 'read',
        'Bdus\\Controllers\\Dashboard::listBlocks'                            => 'read',
        'Bdus\\Controllers\\Dashboard::getBlockData'                          => 'read',
        'Bdus\\Controllers\\Dashboard::materialise'                           => 'read',
        'Bdus\\Controllers\\Dashboard::createBlock'                           => 'read',
        'Bdus\\Controllers\\Dashboard::updateBlock'                           => 'read',
        'Bdus\\Controllers\\Dashboard::deleteBlock'                           => 'read',
        'Bdus\\Controllers\\Dashboard::reorder'                               => 'read',
        'Bdus\\Controllers\\Dashboard::saveMine'                              => 'read',

        // ── Groups & permissions (#78) — admin only ──────────────────────────
        'Bdus\\Controllers\\Groups::listGroups'                    => 'admin',
        'Bdus\\Controllers\\Groups::getGroup'                      => 'admin',
        'Bdus\\Controllers\\Groups::createGroup'                   => 'admin',
        'Bdus\\Controllers\\Groups::updateGroup'                   => 'admin',
        'Bdus\\Controllers\\Groups::deleteGroup'                   => 'admin',
        'Bdus\\Controllers\\Groups::setMembers'                    => 'admin',
        'Bdus\\Controllers\\Groups::setRules'                      => 'admin',
        'Bdus\\Controllers\\Groups::setLayouts'                    => 'admin',
        'Bdus\\Controllers\\Groups::getUserGroups'                 => 'admin',
        'Bdus\\Controllers\\Groups::setUserGroups'                 => 'admin',
        'Bdus\\Controllers\\Groups::listLocks'                     => 'admin',
        'Bdus\\Controllers\\Groups::createLock'                    => 'admin',
        'Bdus\\Controllers\\Groups::updateLock'                    => 'admin',
        'Bdus\\Controllers\\Groups::deleteLock'                    => 'admin',

        // ── Super-admin (privilege = 1) — schema config and raw SQL ──────────
        'Bdus\\Controllers\\Config::getAppProperties'              => 'super_admin',
        'Bdus\\Controllers\\Config::save_app_properties'           => 'super_admin',
        'Bdus\\Controllers\\Config::purgeImagePreset'              => 'super_admin',
        'Bdus\\Controllers\\Config::getCharMaps'                   => 'super_admin',
        'Bdus\\Controllers\\Config::saveCharMaps'                  => 'super_admin',
        'Bdus\\Controllers\\Config::getTableList'                  => 'super_admin',
        'Bdus\\Controllers\\Config::listDbObjects'                 => 'super_admin',
        'Bdus\\Controllers\\Config::getDbObject'                   => 'super_admin',
        'Bdus\\Controllers\\Config::activateDbObject'              => 'super_admin',
        'Bdus\\Controllers\\Config::setTableActive'                => 'super_admin',
        'Bdus\\Controllers\\Config::refreshViewWritable'           => 'super_admin',
        'Bdus\\Controllers\\Config::add_new_tb'                    => 'super_admin',
        'Bdus\\Controllers\\Config::sortTables'                    => 'super_admin',
        'Bdus\\Controllers\\Config::getTableConfig'                => 'super_admin',
        'Bdus\\Controllers\\Config::save_tb_data'                  => 'super_admin',
        'Bdus\\Controllers\\Config::delete_tb'                     => 'super_admin',
        'Bdus\\Controllers\\Config::rename_tb'                     => 'super_admin',
        'Bdus\\Controllers\\Config::getFldStructure'               => 'super_admin',
        'Bdus\\Controllers\\Config::getFldList'                    => 'super_admin',
        'Bdus\\Controllers\\Config::add_new_fld'                   => 'super_admin',
        'Bdus\\Controllers\\Config::addSystemFields'               => 'super_admin',
        'Bdus\\Controllers\\Config::save_fld_properties'           => 'super_admin',
        'Bdus\\Controllers\\Config::delete_column'                 => 'super_admin',
        'Bdus\\Controllers\\Config::rename_column'                 => 'super_admin',
        'Bdus\\Controllers\\Config::getGeoFaceConfig'              => 'super_admin',
        'Bdus\\Controllers\\Config::save_geoface_properties'       => 'super_admin',
        'Bdus\\Controllers\\Config::uploadGeoFile'                 => 'super_admin',
        'Bdus\\Controllers\\Config::delete_local_geofile'          => 'super_admin',
        'Bdus\\Controllers\\Config::getValidationReport'           => 'super_admin',
        'Bdus\\Controllers\\Config::fix'                           => 'super_admin',
        'Bdus\\Controllers\\Config::getRelations'                  => 'super_admin',
        'Bdus\\Controllers\\Config::saveRelation'                  => 'super_admin',
        'Bdus\\Controllers\\Config::deleteRelation'                => 'super_admin',
        'Bdus\\Controllers\\Config::applyAllConstraints'           => 'super_admin',
        'Bdus\\Controllers\\Config::getIndexes'                    => 'super_admin',
        'Bdus\\Controllers\\Config::saveIndex'                     => 'super_admin',
        'Bdus\\Controllers\\Config::deleteIndex'                   => 'super_admin',
        'Bdus\\Controllers\\Config::activateFuzzyDate'             => 'super_admin',
        'Bdus\\Controllers\\Config::deactivateFuzzyDate'           => 'super_admin',
        'Bdus\\Controllers\\Config::activateOsteology'             => 'super_admin',
        'Bdus\\Controllers\\Config::deactivateOsteology'           => 'super_admin',
        'Bdus\\Controllers\\Config::activatePleiades'              => 'super_admin',
        'Bdus\\Controllers\\Config::deactivatePleiades'            => 'super_admin',
        'Bdus\\Controllers\\Config::activateRadiocarbon'           => 'super_admin',
        'Bdus\\Controllers\\Config::dbml_export'                   => 'super_admin',
        'Bdus\\Controllers\\Config::dbml_preview'                  => 'super_admin',
        'Bdus\\Controllers\\Config::dbml_apply'                    => 'super_admin',
        'Bdus\\Controllers\\FrontpageEditor::saveWelcome'         => 'super_admin',
        'Bdus\\Controllers\\Templates::getTableList'               => 'super_admin',
        'Bdus\\Controllers\\Templates::getTemplateList'            => 'super_admin',
        'Bdus\\Controllers\\Templates::getTemplate'                => 'super_admin',
        'Bdus\\Controllers\\Templates::saveTemplate'               => 'super_admin',
        'Bdus\\Controllers\\Templates::deleteTemplate'             => 'super_admin',
        'Bdus\\Controllers\\Templates::renameTemplate'             => 'super_admin',
        // Kept at 'admin' to match the actual controller-level enforcement
        // (Authorization::can('admin') in SearchReplace.php) — API-key and
        // JWT auth must agree on this threshold.
        'Bdus\\Controllers\\SearchReplace::getTableList'          => 'admin',
        'Bdus\\Controllers\\SearchReplace::getFieldList'          => 'admin',
        'Bdus\\Controllers\\SearchReplace::doReplace'             => 'admin',
        'Bdus\\Controllers\\FreeSql::verifyPassword'              => 'super_admin',
        'Bdus\\Controllers\\FreeSql::runSql'                      => 'super_admin',

        // ── Zotero integration ────────────────────────────────────────────────
        'Bdus\\Controllers\\Zotero::getLibs'                       => 'edit',
        'Bdus\\Controllers\\Zotero::addLib'                        => 'admin',
        'Bdus\\Controllers\\Zotero::deleteLib'                     => 'admin',
        'Bdus\\Controllers\\Zotero::search'                        => 'edit',
        'Bdus\\Controllers\\Zotero::getLinks'                      => 'read',
        'Bdus\\Controllers\\Zotero::addLink'                       => 'edit',
        'Bdus\\Controllers\\Zotero::editLink'                      => 'edit',
        'Bdus\\Controllers\\Zotero::deleteLink'                    => 'edit',
        'Bdus\\Controllers\\Zotero::syncRecord'                    => 'edit',
        'Bdus\\Controllers\\Zotero::syncAll'                       => 'admin',

        // ── Pleiades gazetteer integration ──────────────────────────────────────
        'Bdus\\Controllers\\Lap::activate'                          => 'super_admin',
        'Bdus\\Controllers\\Lap::deactivate'                        => 'super_admin',
        'Bdus\\Controllers\\Lap::getStyle'                          => 'super_admin',
        'Bdus\\Controllers\\Lap::saveStyle'                         => 'super_admin',
        'Bdus\\Controllers\\Lap::previewStyle'                      => 'super_admin',
        'Bdus\\Controllers\\Lap::open'                              => 'admin',
        'Bdus\\Controllers\\Lap::preview'                           => 'admin',
        'Bdus\\Controllers\\Lap::run'                               => 'admin',
        'Bdus\\Controllers\\Lap::pending'                           => 'admin',
        'Bdus\\Controllers\\Lap::attach'                            => 'admin',
        'Bdus\\Controllers\\Lap::export'                            => 'admin',
        'Bdus\\Controllers\\Lap::drawings'                          => 'read',
        'Bdus\\Controllers\\Lap::sheets'                            => 'read',
        'Bdus\\Controllers\\Lap::drawing'                           => 'read',
        'Bdus\\Controllers\\Pleiades::search'                      => 'edit',
        'Bdus\\Controllers\\Pleiades::getPlace'                    => 'edit',
    ];

    /**
     * Routes a key scoped by a group may reach even when its tier is below the
     * route's level (a public key is typically tier 39 plus a group). They are
     * the data routes whose controllers check the table, and the row, against
     * the key's group rules; everything else stays out of reach of such keys.
     * Only 'read' and 'edit' routes qualify. See Router::apiKeyMayReach().
     */
    public const GROUP_KEY_ROUTES = [
        'Bdus\\Controllers\\Home::listTables',
        'Bdus\\Controllers\\Record::getRecord',
        'Bdus\\Controllers\\Record::getRecords',
        'Bdus\\Controllers\\Record::exportRecords',
        'Bdus\\Controllers\\Record::getFieldOptions',
        'Bdus\\Controllers\\Record::checkUnique',
        'Bdus\\Controllers\\Record::searchLinkCandidates',
        'Bdus\\Controllers\\Record::getRsMatrix',
        'Bdus\\Controllers\\Record::getDeletedRecords',
        'Bdus\\Controllers\\Record::getVersions',
        'Bdus\\Controllers\\Record::getVersionDiff',
        'Bdus\\Controllers\\Search::getAdvancedConfig',
        'Bdus\\Controllers\\Search::getUsedValues',
        'Bdus\\Controllers\\File::getFiles',
        'Bdus\\Controllers\\File::download',
        'Bdus\\Controllers\\Chart::getData',
        'Bdus\\Controllers\\AssemblageAnalysis::getSources',
        'Bdus\\Controllers\\AssemblageAnalysis::getTableMeta',
        'Bdus\\Controllers\\AssemblageAnalysis::getData',
        'Bdus\\Controllers\\Geoface::getGeoJson',
        'Bdus\\Controllers\\Chrono::timeline',
        'Bdus\\Controllers\\Chrono::related',
        'Bdus\\Controllers\\Record::saveRecord',
        'Bdus\\Controllers\\Record::erase',
        'Bdus\\Controllers\\Record::duplicateRecord',
        'Bdus\\Controllers\\Record::erasePlugins',
        'Bdus\\Controllers\\Record::checkPluginsBeforeDelete',
        'Bdus\\Controllers\\Record::filesBeforeDelete',
        'Bdus\\Controllers\\Record::uploadFile',
        'Bdus\\Controllers\\Record::linkFile',
        'Bdus\\Controllers\\Record::deleteFile',
        'Bdus\\Controllers\\Record::unlinkFile',
        'Bdus\\Controllers\\Record::addRs',
        'Bdus\\Controllers\\Record::deleteRs',
        'Bdus\\Controllers\\Record::addManualLink',
        'Bdus\\Controllers\\Record::deleteManualLink',
        'Bdus\\Controllers\\Geoface::saveNew',
        'Bdus\\Controllers\\Geoface::updateGeometry',
        'Bdus\\Controllers\\Geoface::eraseGeometry',
        'Bdus\\Controllers\\Mcp::handle',
    ];

    /**
     * Routes at level 'read' that write something: closed to a read-only API key, together
     * with every route above 'read'. Mcp::handle is not here: it is one route for all tools,
     * and the server refuses the ones that write.
     */
    public const READ_LEVEL_WRITES = [
        'Bdus\\Controllers\\Dashboard::materialise',
        'Bdus\\Controllers\\Dashboard::createBlock',
        'Bdus\\Controllers\\Dashboard::updateBlock',
        'Bdus\\Controllers\\Dashboard::deleteBlock',
        'Bdus\\Controllers\\Dashboard::reorder',
        'Bdus\\Controllers\\Dashboard::saveMine',
    ];

    public static function readOnlyKeyMayReach(string $ctrl, string $method, string $required): bool
    {
        return $required === 'read' && !in_array($ctrl . '::' . $method, self::READ_LEVEL_WRITES, true);
    }

    /**
     * Routes that accept the session cookie instead of the Authorization header, and only
     * for GET requests: the ones that send a file to a browser tag (`<img>`, a link, a PDF
     * viewer) which cannot add a header. Never list a route that changes anything: the cookie
     * would make it forgeable from another site. See Auth\SessionCookie.
     */
    public const COOKIE_ROUTES = [
        'Bdus\\Controllers\\File::download',
        'Bdus\\Controllers\\File::serveDerived',
    ];

    /**
     * Public routes that still identify the caller when credentials are sent, without ever requiring
     * them: they answer anonymous callers too, and decide per request what they may see (a derived image
     * of a file marked public goes to anyone; any other goes to who may read the original).
     */
    public const OPTIONAL_AUTH_ROUTES = [
        'Bdus\\Controllers\\File::serveDerived',
    ];

    public static function authIsOptional(string $ctrl, string $method): bool
    {
        return in_array($ctrl . '::' . $method, self::OPTIONAL_AUTH_ROUTES, true);
    }

    public static function acceptsCookie(string $ctrl, string $method): bool
    {
        return in_array($ctrl . '::' . $method, self::COOKIE_ROUTES, true);
    }

    /**
     * Can an API key with this tier (and optional group) pass the route gate for
     * $ctrl::$method? The tier decides first; failing that, a key with a group
     * reaches the GROUP_KEY_ROUTES whose level is 'read' or 'edit', and the
     * controller then applies the group's rules to the table and row at hand.
     */
    public static function apiKeyMayReach(string $ctrl, string $method, string $required, ?int $tier, ?int $groupId): bool
    {
        if ($tier !== null) {
            $byTier = match ($required) {
                'read'        => $tier <= \Auth\Authorization::READ,
                'edit'        => $tier <= \Auth\Authorization::CREATE,
                'admin'       => $tier <= \Auth\Authorization::ADM,
                'super_admin' => $tier <= \Auth\Authorization::SUPERADM,
                default       => false,
            };
            if ($byTier) {
                return true;
            }
        }

        return !empty($groupId)
            && in_array($required, ['read', 'edit'], true)
            && in_array($ctrl . '::' . $method, self::GROUP_KEY_ROUTES, true);
    }

    /**
     * Look up the minimum privilege required for a given controller::method.
     *
     * Returns 'super_admin' (safest) for any pair not explicitly listed in ROUTE_PRIVILEGE.
     */
    public static function requiredPrivilege(string $ctrl, string $method): string
    {
        return self::ROUTE_PRIVILEGE[$ctrl . '::' . $method] ?? 'super_admin';
    }

    /**
     * First-path segments that are never an application name: they are served
     * by the web server or map to the app-independent API surface below.
     * Kept in sync with DB\System\CreateApp::RESERVED_NAMES and
     * bdus-app/src/router/index.js.
     */
    private const RESERVED_SEGMENTS = [
        'api', 'index.php', 'projects', 'cache',
        'assets', 'favicon.ico', 'favicon.svg',
        'login', 'oauth-callback', 'new-app',
    ];

    /**
     * The only endpoints reachable at a bare `/api/...` path (no `/{app}/`
     * prefix): the genuinely instance-level ones — no application exists or is
     * selected yet. Everything else, including the rest of `/api/auth/*`
     * (login, register, password-reset, refresh, logout, oauth), is
     * application-scoped and MUST be called as `/{app}/api/...` (v5.9.0 — the
     * legacy `?app=` / JWT-only form is gone).
     *
     * Keys are `ShortClassName::method` (the `Bdus\Controllers\` prefix stripped).
     */
    private const APP_INDEPENDENT = [
        'Login::listApps',                    // GET  /api/auth/apps    — lists every app
        'NewApp::getStatus', 'NewApp::create', // GET/POST /api/new-app  — the app does not exist yet
        'Info::getInfo',                      // GET  /api/info         — instance changelog
    ];

    /**
     * Split the current request path into an optional leading application
     * segment and the API path that FastRoute matches.
     *
     * Clean-path scheme (v5.9.0+):
     *   /{app}/api/records/us  → ['{app}', '/api/records/us']  application-scoped
     *   /api/auth/login        → [null,    '/api/auth/login']   app-independent
     *   /{app}/data            → [null,    '/{app}/data']       not an API path
     *
     * Memoised: dispatch() and lib/bootstrap.php both call this and must see
     * the same answer within one request.
     *
     * @return array{0: ?string, 1: string}  [app|null, path-without-app-segment]
     */
    public static function resolveRequest(): array
    {
        static $memo = [];
        $key = ($_SERVER['REQUEST_URI'] ?? '/') . '|' . ($_SERVER['SCRIPT_NAME'] ?? '');
        if (isset($memo[$key])) {
            return $memo[$key];
        }

        $path = self::pathFromRequest();

        if (preg_match('#^/([^/]+)(/api(?:/.*)?)$#', $path, $m)
            && !in_array(strtolower($m[1]), self::RESERVED_SEGMENTS, true)
        ) {
            return $memo[$key] = [$m[1], $m[2]];
        }

        return $memo[$key] = [null, $path];
    }

    /**
     * Current request path with the script-directory prefix stripped, so the
     * install works both at a domain root and in a sub-directory.
     */
    private static function pathFromRequest(): string
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }

        return $path === '' ? '/' : $path;
    }

    /**
     * Dispatch the current HTTP request.
     *
     * Modifies $_GET, $_POST, $_REQUEST in place so that Bdus\App and all
     * controllers work without any changes:
     *   - URL path vars  → merged into $_GET and $_REQUEST
     *   - JSON body      → merged into $_POST and $_REQUEST
     *   - $_GET['obj']   → controller class name
     *   - $_GET['method']→ method name
     *
     * Returns [ctrl, method, vars] when a route is found, [null, null, []] for
     * NOT_FOUND.
     *
     * Terminates with a JSON response on METHOD_NOT_ALLOWED (405) and on an
     * application-scoped endpoint reached without the /{app}/ prefix (404).
     */
    public static function dispatch(): array
    {
        $dispatcher = simpleDispatcher(function (RouteCollector $r) {

            // ── Auth ──────────────────────────────────────────────────────────
            $r->addRoute('GET',  '/api/auth/apps',    ['Bdus\\Controllers\\Login', 'listApps']);
            $r->addRoute('POST', '/api/auth/login',   ['Bdus\\Controllers\\Login', 'auth']);
            $r->addRoute('GET',  '/api/auth/refresh', ['Bdus\\Controllers\\Login', 'refresh']);
            $r->addRoute('GET',  '/api/auth/logout',  ['Bdus\\Controllers\\Login', 'out']);
            $r->addRoute('POST', '/api/auth/register',              ['Bdus\\Controllers\\Login', 'register']);
            $r->addRoute('POST', '/api/auth/password-reset/request', ['Bdus\\Controllers\\Login', 'requestPasswordReset']);
            $r->addRoute('POST', '/api/auth/password-reset/confirm', ['Bdus\\Controllers\\Login', 'confirmPasswordReset']);

            // ── OAuth2 ────────────────────────────────────────────────────────
            $r->addRoute('GET',  '/api/auth/oauth/{provider}/redirect', ['Bdus\\Controllers\\OAuth', 'redirect']);
            $r->addRoute('GET',  '/api/auth/oauth/{provider}/callback', ['Bdus\\Controllers\\OAuth', 'callback']);
            $r->addRoute('POST', '/api/auth/oauth/link',                ['Bdus\\Controllers\\OAuth', 'link']);
            $r->addRoute('POST', '/api/auth/oauth/register',            ['Bdus\\Controllers\\OAuth', 'register']);

            // ── Tables / home ─────────────────────────────────────────────────
            $r->addRoute('GET', '/api/tables',     ['Bdus\\Controllers\\Home', 'listTables']);
            $r->addRoute('GET', '/api/migrations', ['Bdus\\Controllers\\Home', 'getMigrations']);

            // ── Info ──────────────────────────────────────────────────────────
            $r->addRoute('GET', '/api/info',     ['Bdus\\Controllers\\Info', 'getInfo']);
            $r->addRoute('GET', '/api/info/app', ['Bdus\\Controllers\\Info', 'getAppInfo']);

            // ── Records ───────────────────────────────────────────────────────
            $r->addRoute('GET',             '/api/record/{tb}/new',           ['Bdus\\Controllers\\Record', 'getRecord']);
            $r->addRoute('GET',             '/api/record/{tb}/{id:\d+}',      ['Bdus\\Controllers\\Record', 'getRecord']);
            $r->addRoute(['GET', 'POST'],   '/api/records/{tb}',              ['Bdus\\Controllers\\Record', 'getRecords']);
            $r->addRoute('GET',             '/api/records/{tb}/export',       ['Bdus\\Controllers\\Record', 'exportRecords']);
            $r->addRoute('POST',            '/api/record/{tb}',               ['Bdus\\Controllers\\Record', 'saveRecord']);
            $r->addRoute('POST',            '/api/record/{tb}/{id:\d+}/duplicate', ['Bdus\\Controllers\\Record', 'duplicateRecord']);
            $r->addRoute('DELETE',          '/api/record/{tb}/{id:\d+}',      ['Bdus\\Controllers\\Record', 'erase']);
            $r->addRoute('GET',             '/api/record/{tb}/templates',     ['Bdus\\Controllers\\Record', 'getTemplates']);
            $r->addRoute('GET',             '/api/record/{tb}/field-options',  ['Bdus\\Controllers\\Record', 'getFieldOptions']);
            $r->addRoute('GET',             '/api/record/{tb}/check-unique',   ['Bdus\\Controllers\\Record', 'checkUnique']);
            $r->addRoute('GET',             '/api/record/{tb}/link-candidates', ['Bdus\\Controllers\\Record', 'searchLinkCandidates']);
            $r->addRoute('GET',             '/api/record/{tb}/deleted',                          ['Bdus\\Controllers\\Record', 'getDeletedRecords']);
            $r->addRoute('GET',             '/api/record/{tb}/check-plugins-before-delete',    ['Bdus\\Controllers\\Record', 'checkPluginsBeforeDelete']);
            $r->addRoute('GET',             '/api/record/{tb}/files-before-delete',            ['Bdus\\Controllers\\Record', 'filesBeforeDelete']);
            $r->addRoute('DELETE',          '/api/record/{tb}/{id:\d+}/plugins',              ['Bdus\\Controllers\\Record', 'erasePlugins']);
            $r->addRoute('GET',             '/api/record/{tb}/{id:\d+}/versions', ['Bdus\\Controllers\\Record', 'getVersions']);
            $r->addRoute('GET',             '/api/version/{id:\d+}',              ['Bdus\\Controllers\\Record', 'getVersionDiff']);
            $r->addRoute('POST',            '/api/version/{id:\d+}/restore',      ['Bdus\\Controllers\\Record', 'restoreVersion']);

            // ── Files ─────────────────────────────────────────────────────────
            $r->addRoute('POST',   '/api/record/{tb}/{id:\d+}/file',       ['Bdus\\Controllers\\Record', 'uploadFile']);
            $r->addRoute('POST',   '/api/record/{tb}/{id:\d+}/link-file', ['Bdus\\Controllers\\Record', 'linkFile']);
            $r->addRoute('DELETE', '/api/file/{fileId:\d+}',              ['Bdus\\Controllers\\Record', 'deleteFile']);
            $r->addRoute('DELETE', '/api/file-link/{linkId:\d+}',         ['Bdus\\Controllers\\Record', 'unlinkFile']);
            $r->addRoute('GET',    '/api/files',                           ['Bdus\\Controllers\\File',   'getFiles']);
            $r->addRoute('GET',    '/api/file/{uuid:[0-9a-f-]+}',          ['Bdus\\Controllers\\File',   'download']);
            $r->addRoute('PATCH',  '/api/file/{fileId:\d+}',              ['Bdus\\Controllers\\File',   'updateFile']);
            $r->addRoute('POST',   '/api/file/{fileId:\d+}/replace',      ['Bdus\\Controllers\\File',   'replaceFile']);
            $r->addRoute('POST',   '/api/file/{fileId:\d+}/transform',    ['Bdus\\Controllers\\File',   'transformFile']);
            $r->addRoute('POST',   '/api/files/sort',                     ['Bdus\\Controllers\\File',   'sortFiles']);
            $r->addRoute('GET',    '/api/file/{preset:[a-z0-9][a-z0-9_-]*}/{uuid:[0-9a-f-]+}.{ext:[a-z0-9]+}', ['Bdus\\Controllers\\File', 'serveDerived']);

            // ── Stratigraphic Relations (RS) ──────────────────────────────────
            $r->addRoute('POST',   '/api/record/{tb}/rs', ['Bdus\\Controllers\\Record', 'addRs']);
            $r->addRoute('DELETE', '/api/rs/{id:\d+}',    ['Bdus\\Controllers\\Record', 'deleteRs']);
            $r->addRoute('GET',    '/api/rs/matrix',      ['Bdus\\Controllers\\Record', 'getRsMatrix']);

            // ── Manual links ──────────────────────────────────────────────────
            $r->addRoute('POST',   '/api/manual-link',          ['Bdus\\Controllers\\Record', 'addManualLink']);
            $r->addRoute('DELETE', '/api/manual-link/{id:\d+}', ['Bdus\\Controllers\\Record', 'deleteManualLink']);

            // ── Search ────────────────────────────────────────────────────────
            $r->addRoute('GET', '/api/search/{tb}/config', ['Bdus\\Controllers\\Search', 'getAdvancedConfig']);
            $r->addRoute('GET', '/api/search/{tb}/values', ['Bdus\\Controllers\\Search', 'getUsedValues']);

            // ── Users ─────────────────────────────────────────────────────────
            $r->addRoute('GET',    '/api/users',                       ['Bdus\\Controllers\\User', 'showList']);
            $r->addRoute('GET',    '/api/user',                        ['Bdus\\Controllers\\User', 'showUserForm']);
            $r->addRoute('GET',    '/api/user/{id:\d+}',               ['Bdus\\Controllers\\User', 'showUserForm']);
            $r->addRoute('POST',   '/api/user',                        ['Bdus\\Controllers\\User', 'saveUserData']);
            $r->addRoute('DELETE', '/api/user/{id:\d+}',               ['Bdus\\Controllers\\User', 'deleteOne']);
            $r->addRoute('POST',   '/api/user/{id:\d+}/revoke',         ['Bdus\\Controllers\\User', 'revokeToken']);

            // ── Configuration ─────────────────────────────────────────────────
            $r->addRoute('GET', '/api/config/app',            ['Bdus\\Controllers\\Config', 'getAppProperties']);
            $r->addRoute('PUT', '/api/config/app',            ['Bdus\\Controllers\\Config', 'save_app_properties']);
            $r->addRoute('POST', '/api/config/image-presets/{name}/purge', ['Bdus\\Controllers\\Config', 'purgeImagePreset']);
            $r->addRoute('GET', '/api/config/char-maps',      ['Bdus\\Controllers\\Config', 'getCharMaps']);
            $r->addRoute('PUT', '/api/config/char-maps',      ['Bdus\\Controllers\\Config', 'saveCharMaps']);
            $r->addRoute('GET', '/api/config/tables',         ['Bdus\\Controllers\\Config', 'getTableList']);
            $r->addRoute('POST',   '/api/config/tables',      ['Bdus\\Controllers\\Config', 'add_new_tb']);
            $r->addRoute('POST',   '/api/config/tables/sort', ['Bdus\\Controllers\\Config', 'sortTables']);
            $r->addRoute('GET',    '/api/config/db-objects',  ['Bdus\\Controllers\\Config', 'listDbObjects']);
            $r->addRoute('GET',    '/api/config/db-objects/{name}',          ['Bdus\\Controllers\\Config', 'getDbObject']);
            $r->addRoute('POST',   '/api/config/db-objects/{name}/activate', ['Bdus\\Controllers\\Config', 'activateDbObject']);
            $r->addRoute('GET',    '/api/config/table/{tb}',  ['Bdus\\Controllers\\Config', 'getTableConfig']);
            $r->addRoute('PUT',    '/api/config/table/{tb}',  ['Bdus\\Controllers\\Config', 'save_tb_data']);
            $r->addRoute('DELETE', '/api/config/table/{tb}',  ['Bdus\\Controllers\\Config', 'delete_tb']);
            $r->addRoute('PUT',    '/api/config/table/{tb}/active', ['Bdus\\Controllers\\Config', 'setTableActive']);
            $r->addRoute('POST',   '/api/config/table/{tb}/view-writable', ['Bdus\\Controllers\\Config', 'refreshViewWritable']);
            $r->addRoute('PATCH',  '/api/config/table/{tb}',  ['Bdus\\Controllers\\Config', 'rename_tb']);
            $r->addRoute('GET',    '/api/config/field-structure', ['Bdus\\Controllers\\Config', 'getFldStructure']);
            $r->addRoute('GET',    '/api/config/table/{tb}/fields',              ['Bdus\\Controllers\\Config', 'getFldList']);
            $r->addRoute('POST',   '/api/config/table/{tb}/field',               ['Bdus\\Controllers\\Config', 'add_new_fld']);
            $r->addRoute('POST',   '/api/config/table/{tb}/system-fields',       ['Bdus\\Controllers\\Config', 'addSystemFields']);
            $r->addRoute('POST',   '/api/config/table/{tb}/fields/sort',         ['Bdus\\Controllers\\Config', 'sortFields']);
            $r->addRoute('PUT',    '/api/config/table/{tb}/field/{fld}',         ['Bdus\\Controllers\\Config', 'save_fld_properties']);
            $r->addRoute('DELETE', '/api/config/table/{tb}/field/{fld}',         ['Bdus\\Controllers\\Config', 'delete_column']);
            $r->addRoute('PATCH',  '/api/config/table/{tb}/field/{fld}',         ['Bdus\\Controllers\\Config', 'rename_column']);
            $r->addRoute('POST',   '/api/config/table/{tb}/fuzzy-date', ['Bdus\\Controllers\\Config', 'activateFuzzyDate']);
            $r->addRoute('DELETE', '/api/config/table/{tb}/fuzzy-date', ['Bdus\\Controllers\\Config', 'deactivateFuzzyDate']);
            $r->addRoute('POST',   '/api/config/table/{tb}/osteology',  ['Bdus\\Controllers\\Config', 'activateOsteology']);
            $r->addRoute('DELETE', '/api/config/table/{tb}/osteology',  ['Bdus\\Controllers\\Config', 'deactivateOsteology']);
            $r->addRoute('POST',   '/api/config/table/{tb}/radiocarbon', ['Bdus\\Controllers\\Config', 'activateRadiocarbon']);
            $r->addRoute('DELETE', '/api/config/table/{tb}/radiocarbon', ['Bdus\\Controllers\\Config', 'deactivateRadiocarbon']);
            $r->addRoute('POST',   '/api/config/table/{tb}/lap',  ['Bdus\\Controllers\\Lap', 'activate']);
            $r->addRoute('DELETE', '/api/config/table/{tb}/lap',  ['Bdus\\Controllers\\Lap', 'deactivate']);
            $r->addRoute('GET',    '/api/config/table/{tb}/lap/style', ['Bdus\\Controllers\\Lap', 'getStyle']);
            $r->addRoute('POST',   '/api/config/table/{tb}/lap/style', ['Bdus\\Controllers\\Lap', 'saveStyle']);
            $r->addRoute('POST',   '/api/config/table/{tb}/lap/style/preview', ['Bdus\\Controllers\\Lap', 'previewStyle']);
            $r->addRoute('POST',   '/api/lap/open',               ['Bdus\\Controllers\\Lap', 'open']);
            $r->addRoute('POST',   '/api/lap/{tb}/preview',       ['Bdus\\Controllers\\Lap', 'preview']);
            $r->addRoute('POST',   '/api/lap/{tb}/import',        ['Bdus\\Controllers\\Lap', 'run']);
            $r->addRoute('GET',    '/api/lap/{tb}/pending',       ['Bdus\\Controllers\\Lap', 'pending']);
            $r->addRoute('POST',   '/api/lap/{tb}/attach',        ['Bdus\\Controllers\\Lap', 'attach']);
            $r->addRoute('GET',    '/api/lap/{tb}/export',        ['Bdus\\Controllers\\Lap', 'export']);
            $r->addRoute('GET',    '/api/lap/{tb}/sheets',        ['Bdus\\Controllers\\Lap', 'sheets']);
            $r->addRoute('GET',    '/api/lap/{tb}/record/{id:\d+}', ['Bdus\\Controllers\\Lap', 'drawings']);
            $r->addRoute('GET',    '/api/lap/{tb}/drawing/{drawing:\d+}', ['Bdus\\Controllers\\Lap', 'drawing']);
            $r->addRoute('POST',   '/api/config/table/{tb}/pleiades',   ['Bdus\\Controllers\\Config', 'activatePleiades']);
            $r->addRoute('DELETE', '/api/config/table/{tb}/pleiades',   ['Bdus\\Controllers\\Config', 'deactivatePleiades']);
            $r->addRoute('GET',    '/api/config/geoface',     ['Bdus\\Controllers\\Config', 'getGeoFaceConfig']);
            $r->addRoute('PUT',    '/api/config/geoface',     ['Bdus\\Controllers\\Config', 'save_geoface_properties']);
            $r->addRoute('POST',   '/api/config/geofile',     ['Bdus\\Controllers\\Config', 'uploadGeoFile']);
            $r->addRoute('DELETE', '/api/config/geofile',     ['Bdus\\Controllers\\Config', 'delete_local_geofile']);
            $r->addRoute('GET',    '/api/config/validation',      ['Bdus\\Controllers\\Config', 'getValidationReport']);
            $r->addRoute('POST',   '/api/config/validation/fix',  ['Bdus\\Controllers\\Config', 'fix']);
            $r->addRoute('GET',    '/api/config/relations',        ['Bdus\\Controllers\\Config', 'getRelations']);
            $r->addRoute('POST',   '/api/config/relations',        ['Bdus\\Controllers\\Config', 'saveRelation']);
            $r->addRoute('PUT',    '/api/config/relations/{id}',   ['Bdus\\Controllers\\Config', 'saveRelation']);
            $r->addRoute('DELETE', '/api/config/relations/{id}',   ['Bdus\\Controllers\\Config', 'deleteRelation']);
            $r->addRoute('POST',   '/api/config/apply-constraints',['Bdus\\Controllers\\Config', 'applyAllConstraints']);
            $r->addRoute('GET',    '/api/config/table/{tb}/indexes',        ['Bdus\\Controllers\\Config', 'getIndexes']);
            $r->addRoute('POST',   '/api/config/table/{tb}/indexes',        ['Bdus\\Controllers\\Config', 'saveIndex']);
            $r->addRoute('DELETE', '/api/config/table/{tb}/indexes/{id}',   ['Bdus\\Controllers\\Config', 'deleteIndex']);
            $r->addRoute('GET',    '/api/config/dbml',         ['Bdus\\Controllers\\Config', 'dbml_export']);
            $r->addRoute('POST',   '/api/config/dbml/preview', ['Bdus\\Controllers\\Config', 'dbml_preview']);
            $r->addRoute('POST',   '/api/config/dbml/apply',   ['Bdus\\Controllers\\Config', 'dbml_apply']);

            // ── Admin ─────────────────────────────────────────────────────────
            $r->addRoute('POST', '/api/admin/check-password', ['Bdus\\Controllers\\ConfirmAdminPwd', 'check_pwd']);

            // ── Backups ───────────────────────────────────────────────────────
            $r->addRoute('GET',    '/api/backups',                   ['Bdus\\Controllers\\Backup', 'listBackups']);
            $r->addRoute('POST',   '/api/backups',                   ['Bdus\\Controllers\\Backup', 'doBackup']);
            $r->addRoute('DELETE', '/api/backup/{file:.+}',          ['Bdus\\Controllers\\Backup', 'deleteBackup']);
            $r->addRoute('POST',   '/api/backup/{file:.+}/restore',  ['Bdus\\Controllers\\Backup', 'restoreBackup']);
            $r->addRoute('GET',    '/api/backup/{file:.+}/download', ['Bdus\\Controllers\\Backup', 'downloadBackup']);

            // ── Logs ──────────────────────────────────────────────────────────
            $r->addRoute('GET',  '/api/logs',       ['Bdus\\Controllers\\Debug', 'getLogs']);
            $r->addRoute('POST', '/api/logs/purge', ['Bdus\\Controllers\\Debug', 'purgeLogs']);

            // ── Charts ────────────────────────────────────────────────────────
            $r->addRoute('GET',    '/api/charts',                  ['Bdus\\Controllers\\Chart', 'listCharts']);
            $r->addRoute('POST',   '/api/charts',                  ['Bdus\\Controllers\\Chart', 'saveChart']);
            $r->addRoute('GET',    '/api/chart/data',              ['Bdus\\Controllers\\Chart', 'getData']);
            $r->addRoute('POST',   '/api/chart/data',              ['Bdus\\Controllers\\Chart', 'getData']);
            $r->addRoute('POST',   '/api/chart/{id:\d+}',          ['Bdus\\Controllers\\Chart', 'updateChart']);
            $r->addRoute('POST',   '/api/chart/{id:\d+}/share',    ['Bdus\\Controllers\\Chart', 'shareChart']);
            $r->addRoute('POST',   '/api/chart/{id:\d+}/unshare',  ['Bdus\\Controllers\\Chart', 'unshareChart']);
            $r->addRoute('DELETE', '/api/chart/{id:\d+}',          ['Bdus\\Controllers\\Chart', 'deleteChart']);

            // ── Assemblage Analysis ───────────────────────────────────────────
            $r->addRoute('GET',    '/api/assemblages',                          ['Bdus\\Controllers\\AssemblageAnalysis', 'listAnalyses']);
            $r->addRoute('POST',   '/api/assemblages',                          ['Bdus\\Controllers\\AssemblageAnalysis', 'save']);
            $r->addRoute('GET',    '/api/assemblage/sources',                   ['Bdus\\Controllers\\AssemblageAnalysis', 'getSources']);
            $r->addRoute('GET',    '/api/assemblage/table-meta',                ['Bdus\\Controllers\\AssemblageAnalysis', 'getTableMeta']);
            $r->addRoute('POST',   '/api/assemblage/data',                      ['Bdus\\Controllers\\AssemblageAnalysis', 'getData']);
            $r->addRoute('POST',   '/api/assemblage/{id:\d+}',                  ['Bdus\\Controllers\\AssemblageAnalysis', 'update']);
            $r->addRoute('POST',   '/api/assemblage/{id:\d+}/share',            ['Bdus\\Controllers\\AssemblageAnalysis', 'share']);
            $r->addRoute('POST',   '/api/assemblage/{id:\d+}/unshare',          ['Bdus\\Controllers\\AssemblageAnalysis', 'unshare']);
            $r->addRoute('DELETE', '/api/assemblage/{id:\d+}',                  ['Bdus\\Controllers\\AssemblageAnalysis', 'delete']);

            // ── Saved queries ─────────────────────────────────────────────────
            $r->addRoute('GET',    '/api/saved-queries',                    ['Bdus\\Controllers\\SavedQueries', 'listQueries']);
            $r->addRoute('POST',   '/api/saved-queries',                    ['Bdus\\Controllers\\SavedQueries', 'saveQuery']);
            $r->addRoute('POST',   '/api/saved-query/{id:\d+}/share',      ['Bdus\\Controllers\\SavedQueries', 'shareQuery']);
            $r->addRoute('POST',   '/api/saved-query/{id:\d+}/unshare',    ['Bdus\\Controllers\\SavedQueries', 'unshareQuery']);
            $r->addRoute('DELETE', '/api/saved-query/{id:\d+}',            ['Bdus\\Controllers\\SavedQueries', 'deleteQuery']);

            // ── API keys ──────────────────────────────────────────────────────
            $r->addRoute('GET',    '/api/api-keys',                 ['Bdus\\Controllers\\Api', 'listKeys']);
            $r->addRoute('POST',   '/api/api-keys',                 ['Bdus\\Controllers\\Api', 'createKey']);
            $r->addRoute('POST',   '/api/api-key/{id:\d+}/revoke',  ['Bdus\\Controllers\\Api', 'revokeKey']);
            $r->addRoute('DELETE', '/api/api-key/{id:\d+}',         ['Bdus\\Controllers\\Api', 'deleteKey']);
            $r->addRoute('PUT',    '/api/api-key/{id:\d+}',         ['Bdus\\Controllers\\Api', 'editKey']);
            $r->addRoute('POST',   '/api/api-key/{id:\d+}/disable', ['Bdus\\Controllers\\Api', 'disableKey']);
            $r->addRoute('POST',   '/api/api-key/{id:\d+}/enable',  ['Bdus\\Controllers\\Api', 'enableKey']);

            // MCP prompts (super_admin)
            $r->addRoute('GET',    '/api/mcp-prompts',              ['Bdus\\Controllers\\McpPrompts', 'listPrompts']);
            $r->addRoute('POST',   '/api/mcp-prompts',              ['Bdus\\Controllers\\McpPrompts', 'createPrompt']);
            $r->addRoute('PUT',    '/api/mcp-prompts/order',        ['Bdus\\Controllers\\McpPrompts', 'reorderPrompts']);
            $r->addRoute('PUT',    '/api/mcp-prompt/{id:\d+}',      ['Bdus\\Controllers\\McpPrompts', 'updatePrompt']);
            $r->addRoute('DELETE', '/api/mcp-prompt/{id:\d+}',      ['Bdus\\Controllers\\McpPrompts', 'deletePrompt']);

            // Groups & permissions (#78)
            $r->addRoute('GET',    '/api/groups',                   ['Bdus\\Controllers\\Groups', 'listGroups']);
            $r->addRoute('POST',   '/api/groups',                   ['Bdus\\Controllers\\Groups', 'createGroup']);
            $r->addRoute('GET',    '/api/group/{id:\d+}',           ['Bdus\\Controllers\\Groups', 'getGroup']);
            $r->addRoute('PUT',    '/api/group/{id:\d+}',           ['Bdus\\Controllers\\Groups', 'updateGroup']);
            $r->addRoute('DELETE', '/api/group/{id:\d+}',           ['Bdus\\Controllers\\Groups', 'deleteGroup']);
            $r->addRoute('PUT',    '/api/group/{id:\d+}/members',   ['Bdus\\Controllers\\Groups', 'setMembers']);
            $r->addRoute('PUT',    '/api/group/{id:\d+}/rules',     ['Bdus\\Controllers\\Groups', 'setRules']);
            $r->addRoute('PUT',    '/api/group/{id:\d+}/layouts',   ['Bdus\\Controllers\\Groups', 'setLayouts']);
            $r->addRoute('GET',    '/api/user/{id:\d+}/groups',     ['Bdus\\Controllers\\Groups', 'getUserGroups']);
            $r->addRoute('PUT',    '/api/user/{id:\d+}/groups',     ['Bdus\\Controllers\\Groups', 'setUserGroups']);

            // Move users and keys from a data level to Enter + system group, and back
            $r->addRoute('POST',   '/api/user/{id:\d+}/move-to-group',     ['Bdus\\Controllers\\LevelMigration', 'moveUser']);
            $r->addRoute('POST',   '/api/user/{id:\d+}/restore-level',     ['Bdus\\Controllers\\LevelMigration', 'restoreUser']);
            $r->addRoute('POST',   '/api/api-key/{id:\d+}/move-to-group',  ['Bdus\\Controllers\\LevelMigration', 'moveKey']);
            $r->addRoute('POST',   '/api/api-key/{id:\d+}/restore-level',  ['Bdus\\Controllers\\LevelMigration', 'restoreKey']);
            $r->addRoute('POST',   '/api/levels/move-to-groups',            ['Bdus\\Controllers\\LevelMigration', 'moveAll']);
            $r->addRoute('GET',    '/api/locks',                    ['Bdus\\Controllers\\Groups', 'listLocks']);
            $r->addRoute('POST',   '/api/locks',                    ['Bdus\\Controllers\\Groups', 'createLock']);
            $r->addRoute('PUT',    '/api/lock/{id:\d+}',            ['Bdus\\Controllers\\Groups', 'updateLock']);
            $r->addRoute('DELETE', '/api/lock/{id:\d+}',            ['Bdus\\Controllers\\Groups', 'deleteLock']);

            // ── Dashboard ─────────────────────────────────────────────────────
            $r->addRoute('GET',    '/api/dashboard',                    ['Bdus\\Controllers\\Dashboard', 'getDashboard']);
            $r->addRoute('GET',    '/api/dashboard/blocks',             ['Bdus\\Controllers\\Dashboard', 'listBlocks']);
            $r->addRoute('POST',   '/api/dashboard/blocks',             ['Bdus\\Controllers\\Dashboard', 'createBlock']);
            $r->addRoute('POST',   '/api/dashboard/materialise',        ['Bdus\\Controllers\\Dashboard', 'materialise']);
            $r->addRoute('PUT',    '/api/dashboard/order',              ['Bdus\\Controllers\\Dashboard', 'reorder']);
            $r->addRoute('PUT',    '/api/dashboard/mine',               ['Bdus\\Controllers\\Dashboard', 'saveMine']);
            $r->addRoute('GET',    '/api/dashboard/blocks/{id:\d+}/data', ['Bdus\\Controllers\\Dashboard', 'getBlockData']);
            $r->addRoute('PUT',    '/api/dashboard/blocks/{id:\d+}',    ['Bdus\\Controllers\\Dashboard', 'updateBlock']);
            $r->addRoute('DELETE', '/api/dashboard/blocks/{id:\d+}',    ['Bdus\\Controllers\\Dashboard', 'deleteBlock']);

            // ── History ───────────────────────────────────────────────────────
            $r->addRoute('GET', '/api/history', ['Bdus\\Controllers\\MyHistory', 'getHistory']);

            // ── Welcome / frontpage ───────────────────────────────────────────
            $r->addRoute('GET', '/api/welcome', ['Bdus\\Controllers\\FrontpageEditor', 'getWelcome']);
            $r->addRoute('PUT', '/api/welcome', ['Bdus\\Controllers\\FrontpageEditor', 'saveWelcome']);

            // ── Print templates ───────────────────────────────────────────────
            $r->addRoute('GET',    '/api/templates',                   ['Bdus\\Controllers\\Templates', 'getTableList']);
            $r->addRoute('GET',    '/api/templates/{tb}',              ['Bdus\\Controllers\\Templates', 'getTemplateList']);
            $r->addRoute('GET',    '/api/template/{tb}/{name}',        ['Bdus\\Controllers\\Templates', 'getTemplate']);
            $r->addRoute('POST',   '/api/template/{tb}/{name}',        ['Bdus\\Controllers\\Templates', 'saveTemplate']);
            $r->addRoute('DELETE', '/api/template/{tb}/{name}',        ['Bdus\\Controllers\\Templates', 'deleteTemplate']);
            $r->addRoute('POST',   '/api/template/{tb}/{name}/rename', ['Bdus\\Controllers\\Templates', 'renameTemplate']);

            // ── Chrono ───────────────────────────────────────────────────────
            $r->addRoute('GET', '/api/chrono/timeline',                ['Bdus\\Controllers\\Chrono', 'timeline']);
            $r->addRoute('GET', '/api/chrono/related/{tb}/{id:\d+}',   ['Bdus\\Controllers\\Chrono', 'related']);

            // ── Geoface ───────────────────────────────────────────────────────
            $r->addRoute('GET',    '/api/geoface',         ['Bdus\\Controllers\\Geoface', 'getGeoJson']);
            $r->addRoute('POST',   '/api/geoface/feature', ['Bdus\\Controllers\\Geoface', 'saveNew']);
            $r->addRoute('PUT',    '/api/geoface/feature', ['Bdus\\Controllers\\Geoface', 'updateGeometry']);
            $r->addRoute('DELETE', '/api/geoface/feature', ['Bdus\\Controllers\\Geoface', 'eraseGeometry']);
            $r->addRoute('PUT',    '/api/geoface/color-field', ['Bdus\\Controllers\\Geoface', 'saveColorField']);

            // ── Vocabularies ──────────────────────────────────────────────────
            $r->addRoute('GET',    '/api/vocabularies',          ['Bdus\\Controllers\\Vocabularies', 'list']);
            $r->addRoute('GET',    '/api/vocabularies/usages',  ['Bdus\\Controllers\\Vocabularies', 'usages']);
            $r->addRoute('POST',   '/api/vocabularies',         ['Bdus\\Controllers\\Vocabularies', 'add']);
            $r->addRoute('POST',   '/api/vocabularies/sort',    ['Bdus\\Controllers\\Vocabularies', 'sort']);
            $r->addRoute('PATCH',  '/api/vocabulary/{id:\d+}',  ['Bdus\\Controllers\\Vocabularies', 'edit']);
            $r->addRoute('DELETE', '/api/vocabulary/{id:\d+}',  ['Bdus\\Controllers\\Vocabularies', 'erase']);

            // ── Database actions ──────────────────────────────────────────────
            $r->addRoute('GET',    '/api/db-actions',                   ['Bdus\\Controllers\\DbActions', 'listAvailable']);
            $r->addRoute('GET',    '/api/db-actions/log',               ['Bdus\\Controllers\\DbActions', 'listLog']);
            $r->addRoute('POST',   '/api/db-action/{action:\d+}/preview', ['Bdus\\Controllers\\DbActions', 'previewAction']);
            $r->addRoute('POST',   '/api/db-action/{action:\d+}/run',    ['Bdus\\Controllers\\DbActions', 'runAction']);
            $r->addRoute('GET',    '/api/config/db-actions',            ['Bdus\\Controllers\\DbActions', 'listRegistrations']);
            $r->addRoute('GET',    '/api/config/db-actions/functions',  ['Bdus\\Controllers\\DbActions', 'listFunctions']);
            $r->addRoute('POST',   '/api/config/db-actions',            ['Bdus\\Controllers\\DbActions', 'createRegistration']);
            $r->addRoute('PUT',    '/api/config/db-action/{id:\d+}',    ['Bdus\\Controllers\\DbActions', 'updateRegistration']);
            $r->addRoute('DELETE', '/api/config/db-action/{id:\d+}',    ['Bdus\\Controllers\\DbActions', 'deleteRegistration']);

            // ── Search & replace ──────────────────────────────────────────────
            $r->addRoute('GET',  '/api/search-replace/tables',          ['Bdus\\Controllers\\SearchReplace', 'getTableList']);
            $r->addRoute('GET',  '/api/search-replace/{tb}/fields',     ['Bdus\\Controllers\\SearchReplace', 'getFieldList']);
            $r->addRoute('POST', '/api/search-replace',                 ['Bdus\\Controllers\\SearchReplace', 'doReplace']);

            // ── Free SQL ──────────────────────────────────────────────────────
            $r->addRoute('POST', '/api/free-sql/verify', ['Bdus\\Controllers\\FreeSql', 'verifyPassword']);
            $r->addRoute('POST', '/api/free-sql/run',    ['Bdus\\Controllers\\FreeSql', 'runSql']);

            // ── Data import ───────────────────────────────────────────────────
            $r->addRoute('POST', '/api/upload',              ['Bdus\\Controllers\\Upload', 'chunk']);
            $r->addRoute('GET',  '/api/import/{tb}/fields',  ['Bdus\\Controllers\\Import', 'getTableFields']);
            $r->addRoute('POST', '/api/import/preview-file', ['Bdus\\Controllers\\Import', 'previewFile']);
            $r->addRoute('POST', '/api/import/preview-photos', ['Bdus\\Controllers\\Import', 'previewPhotos']);
            $r->addRoute('POST', '/api/import/data',         ['Bdus\\Controllers\\Import', 'importData']);
            $r->addRoute('POST', '/api/import/geojson',      ['Bdus\\Controllers\\Import', 'importGeoJson']);
            $r->addRoute('POST', '/api/import/photos',       ['Bdus\\Controllers\\Import', 'importPhotos']);

            // ── Widgets ───────────────────────────────────────────────────────
            $r->addRoute('GET', '/api/widgets',       ['Bdus\\Controllers\\Widget', 'listWidgets']);
            $r->addRoute('GET', '/api/widget/{name}', ['Bdus\\Controllers\\Widget', 'serveWidget']);

            // ── Upgrade assistant ─────────────────────────────────────────────
            $r->addRoute('GET',  '/api/upgrade/status', ['Bdus\\Controllers\\Upgrade', 'status']);
            $r->addRoute('POST', '/api/upgrade/major',  ['Bdus\\Controllers\\Upgrade', 'runMajor']);
            $r->addRoute('POST', '/api/upgrade/minor',  ['Bdus\\Controllers\\Upgrade', 'runMinor']);

            // ── New application wizard ────────────────────────────────────────
            $r->addRoute('GET',  '/api/new-app/status', ['Bdus\\Controllers\\NewApp', 'getStatus']);
            $r->addRoute('POST', '/api/new-app',         ['Bdus\\Controllers\\NewApp', 'create']);

            // ── Zotero integration ────────────────────────────────────────────
            $r->addRoute('GET',    '/api/zotero/libs',              ['Bdus\\Controllers\\Zotero', 'getLibs']);
            $r->addRoute('POST',   '/api/zotero/lib',               ['Bdus\\Controllers\\Zotero', 'addLib']);
            $r->addRoute('DELETE', '/api/zotero/lib/{id:\d+}',      ['Bdus\\Controllers\\Zotero', 'deleteLib']);
            $r->addRoute('GET',    '/api/zotero/search',            ['Bdus\\Controllers\\Zotero', 'search']);
            $r->addRoute('GET',    '/api/zotero/links/{tb}/{id:\d+}', ['Bdus\\Controllers\\Zotero', 'getLinks']);
            $r->addRoute('POST',   '/api/zotero/link',              ['Bdus\\Controllers\\Zotero', 'addLink']);
            $r->addRoute('PATCH',  '/api/zotero/link/{id:\d+}',     ['Bdus\\Controllers\\Zotero', 'editLink']);
            $r->addRoute('DELETE', '/api/zotero/link/{id:\d+}',     ['Bdus\\Controllers\\Zotero', 'deleteLink']);
            $r->addRoute('POST',   '/api/zotero/sync/{tb}/{id:\d+}', ['Bdus\\Controllers\\Zotero', 'syncRecord']);
            $r->addRoute('POST',   '/api/zotero/sync',              ['Bdus\\Controllers\\Zotero', 'syncAll']);

            // ── MCP (Model Context Protocol) ───────────────────────────────────
            // POST only: FastRoute answers 405 to GET / DELETE, as the protocol asks.
            $r->addRoute('POST', '/api/mcp', ['Bdus\\Controllers\\Mcp', 'handle']);

            $r->addRoute('GET',    '/api/pleiades/search',           ['Bdus\\Controllers\\Pleiades', 'search']);
            $r->addRoute('GET',    '/api/pleiades/place/{id:\d+}',   ['Bdus\\Controllers\\Pleiades', 'getPlace']);
        });

        // ── Resolve URI ───────────────────────────────────────────────────────
        // resolveRequest() strips the script-directory prefix AND an optional
        // leading /{app} segment; $uri is always the bare /api/... path that
        // the route table is written against.
        $httpMethod        = $_SERVER['REQUEST_METHOD'];
        [$urlApp, $uri]    = self::resolveRequest();

        $routeInfo = $dispatcher->dispatch($httpMethod, $uri);

        switch ($routeInfo[0]) {

            case \FastRoute\Dispatcher::NOT_FOUND:
                return [null, null, []];

            case \FastRoute\Dispatcher::METHOD_NOT_ALLOWED:
                http_response_code(405);
                header('Content-Type: application/json');
                echo json_encode([
                    'status'  => 'error',
                    'code'    => 'method_not_allowed',
                    'message' => 'HTTP method not allowed for this endpoint.',
                    'allowed' => $routeInfo[1],
                ], JSON_UNESCAPED_UNICODE);
                exit;

            case \FastRoute\Dispatcher::FOUND:
                [$ctrl, $method] = $routeInfo[1];
                $vars            = $routeInfo[2];

                // Enforce the clean-path contract (v5.9.0):
                //   application-scoped endpoints  → only at /{app}/api/…
                //   app-independent endpoints     → only at /api/…
                $pair          = substr($ctrl, strlen('Bdus\\Controllers\\')) . '::' . $method;
                $isIndependent = in_array($pair, self::APP_INDEPENDENT, true);

                if ($urlApp === null && !$isIndependent) {
                    self::routeContractError('app_prefix_required',
                        'This endpoint is application-scoped. Call it as /{app}/api/…');
                }
                if ($urlApp !== null && $isIndependent) {
                    self::routeContractError('app_prefix_not_allowed',
                        'This endpoint is application-independent. Call it as /api/…');
                }

                // Make URL path vars available to controllers via $_GET / $_REQUEST.
                $_GET     = array_merge($_GET,     $vars);
                $_REQUEST = array_merge($_REQUEST, $vars);

                // Parse JSON / form-encoded body for non-GET requests so that
                // controllers can read data from $this->post / $this->request.
                self::mergeRequestBody();

                // Set obj/method so Bdus\App::route() dispatches correctly.
                $_GET['obj']    = $ctrl;
                $_GET['method'] = $method;
                $_REQUEST       = array_merge($_REQUEST, [
                    'obj'    => $ctrl,
                    'method' => $method,
                ]);

                return [$ctrl, $method, $vars];
        }

        // Unreachable — satisfies static analysis.
        return [null, null, []];
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Emit a 404 JSON envelope for a request that hit a real route but on the
     * wrong path shape (missing or spurious /{app}/ prefix), then stop.
     */
    private static function routeContractError(string $code, string $message): never
    {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(
            ['status' => 'error', 'code' => $code, 'message' => $message],
            JSON_UNESCAPED_UNICODE
        );
        exit;
    }

    /**
     * Parse the request body and merge it into $_POST / $_REQUEST.
     *
     * PHP auto-populates $_POST only for application/x-www-form-urlencoded and
     * multipart/form-data.  JSON bodies (used for PUT / PATCH / DELETE and some
     * POST requests) must be read manually.
     */
    private static function mergeRequestBody(): void
    {
        if (in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
            return;
        }

        $contentType = trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]);

        if ($contentType === 'application/json') {
            $raw  = file_get_contents('php://input');
            $data = $raw ? (json_decode($raw, true) ?: []) : [];
            // array_replace keeps list bodies (JSON arrays) intact instead of appending.
            $_POST    = array_replace($_POST,    $data);
            $_REQUEST = array_replace($_REQUEST, $data);
        }
        // application/x-www-form-urlencoded and multipart/form-data are
        // already parsed by PHP into $_POST automatically.
    }
}
