<?php declare(strict_types=1);
/*
 * Copyright Daniel Berthereau, 2017-2026
 *
 * This software is governed by the CeCILL license under French law and abiding
 * by the rules of distribution of free software.  You can use, modify and/ or
 * redistribute the software under the terms of the CeCILL license as circulated
 * by CEA, CNRS and INRIA at the following URL "http://www.cecill.info".
 *
 * As a counterpart to the access to the source code and rights to copy, modify
 * and redistribute granted by the license, users are provided only with a
 * limited warranty and the software's author, the holder of the economic
 * rights, and the successive licensors have only limited liability.
 *
 * In this respect, the user's attention is drawn to the risks associated with
 * loading, using, modifying and/or developing or reproducing the software by
 * the user in light of its specific status of free software, that may mean that
 * it is complicated to manipulate, and that also therefore means that it is
 * reserved for developers and experienced professionals having in-depth
 * computer knowledge. Users are therefore encouraged to load and test the
 * software's suitability as regards their requirements in conditions enabling
 * the security of their systems and/or data to be ensured and, more generally,
 * to use and operate it in the same conditions as regards security.
 *
 * The fact that you are presently reading this means that you have had
 * knowledge of the CeCILL license and that you accept its terms.
 */

namespace Common;

// Polyfill core PsrMessage classes for Omeka S < 4.2.
// Check Omeka\Module too because it is not in composer/psr 4 and breaks tests.
if (class_exists(\Omeka\Module::class, false)
    && version_compare(\Omeka\Module::VERSION, '4.2', '<')
) {
    require_once dirname(__DIR__) . '/data/compat/MessageInterface.php';
    require_once dirname(__DIR__) . '/data/compat/PsrInterpolateInterface.php';
    require_once dirname(__DIR__) . '/data/compat/PsrInterpolateTrait.php';
    require_once dirname(__DIR__) . '/data/compat/PsrMessage.php';
}

// PsrMessage may not be autoloaded when Common is upgrading.
if (!class_exists('Common\Stdlib\PsrMessage', false)) {
    if (!interface_exists('Common\Stdlib\PsrInterpolateInterface', false)) {
        require_once __DIR__ . '/Stdlib/PsrInterpolateInterface.php';
    }
    if (!trait_exists('Common\Stdlib\PsrInterpolateTrait', false)) {
        require_once __DIR__ . '/Stdlib/PsrInterpolateTrait.php';
    }
    require_once __DIR__ . '/Stdlib/PsrMessage.php';
}

use Common\Stdlib\PsrMessage;
use Laminas\EventManager\Event;
use Laminas\I18n\Translator\TranslatorInterface;
use Laminas\Mvc\Controller\AbstractController;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Module\Exception\ModuleCannotInstallException;
use Omeka\Module\Manager as ModuleManager;
use Omeka\Settings\AbstractTargetSettings;
use Omeka\Settings\SettingsInterface;

/**
 * This trait allows to manage all methods that should run only once and that
 * are generic to all modules (install and settings).
 *
 * The logic is "config over code": so all settings have just to be set in the
 * main `config/module.config.php` file, inside a key with the lowercase module
 * name,  with sub-keys `config`, `settings`, `site_settings`, `user_settings`
 * and `block_settings`. All the forms have just to be standard Laminas form.
 * Eventual install and uninstall sql can be set in `data/install/` and upgrade
 * code in `data/scripts`.
 *
 * See readme.
 */
trait TraitModule
{
    /**
     * Get the config of the current module.
     *
     * @return array
     */
    public function getConfig()
    {
        return include $this->modulePath() . '/config/module.config.php';
    }

    /**
     * Check if a file exists, is readable, and is not empty.
     */
    protected function isFileReadable(string $filepath): bool
    {
        return file_exists($filepath) && filesize($filepath) && is_readable($filepath);
    }

    /**
     * Get the settings of the current module.
     *
     * The settings are the default config of config, settings, site settings,
     * user settings, block settings, etc.
     *
     * The config of the module is not merged with Omeka main config for
     * services before the end of install. So it is locally cached to avoid to
     * reload and reprocess the file. It is used to manage the forms too.
     */
    protected function getModuleConfig(?string $settingsType = null): ?array
    {
        static $localConfig;

        if (!isset($localConfig)) {
            $space = strtolower(static::NAMESPACE);
            $localConfig = $this->getConfig();
            $localConfig = $localConfig[$space] ?? false;
        }

        if ($localConfig === false) {
            return null;
        }

        return $settingsType
            ? $localConfig[$settingsType] ?? []
            : $localConfig;
    }

    public function install(ServiceLocatorInterface $services): void
    {
        // This method allows to use this trait like a parent.
        $this->installAuto($services);
    }

    protected function installAuto(ServiceLocatorInterface $services): void
    {
        $this->setServiceLocator($services);

        $this->initTranslations();

        /**@var \Laminas\Mvc\I18n\Translator $translator */
        $translator = $services->get(TranslatorInterface::class);

        // Checked first, so nothing is done when the libraries are missing.
        $this->checkExternalAssets();

        $this->preInstall();
        if (!$this->checkDependencies()) {
            if (count($this->dependencies) === 1) {
                $message = new PsrMessage(
                    'This module requires the module "{module}".', // @translate
                    ['module' => reset($this->dependencies)]
                );
            } else {
                $message = new PsrMessage(
                    'This module requires modules "{modules}".', // @translate
                    ['modules' => implode('", "', $this->dependencies)]
                );
            }
            throw new ModuleCannotInstallException((string) $message->setTranslator($translator));
        }

        if (!$this->checkAllResourcesToInstall()) {
            $message = new PsrMessage(
                'This module has resources that cannot be installed.' // @translate
            );
            throw new ModuleCannotInstallException((string) $message->setTranslator($translator));
        }

        $sqlFile = $this->modulePath() . '/data/install/schema.sql';
        if (!$this->checkNewTablesFromFile($sqlFile)) {
            $message = new PsrMessage(
                'This module cannot install its tables, because they exist already. Try to remove them first.' // @translate
            );
            throw new ModuleCannotInstallException((string) $message->setTranslator($translator));
        }

        $this->execSqlFromFile($sqlFile);

        $this
            ->installAllResources()
            ->manageConfig('install')
            ->manageMainSettings('install')
            ->manageSiteSettings('install')
            ->manageUserSettings('install')
            ->postInstall();
    }

    public function uninstall(ServiceLocatorInterface $services): void
    {
        $this->setServiceLocator($services);
        $this->preUninstall();
        $this->execSqlFromFile($this->modulePath() . '/data/install/uninstall.sql');
        $this
            // Don't uninstall user settings, they don't belong to admin.
            // ->manageUserSettings('uninstall')
            ->manageSiteSettings('uninstall')
            ->manageMainSettings('uninstall')
            ->manageConfig('uninstall')
            // ->uninstallAllResources()
            ->postUninstall();
    }

    public function upgrade($oldVersion, $newVersion, ServiceLocatorInterface $services): void
    {
        $this->setServiceLocator($services);

        $this->checkExternalAssets();

        $this->preUpgrade($oldVersion, $newVersion);
        $this->postUpgrade($oldVersion, $newVersion);

        // To clear cache after upgrade avoids some mysterious issues, in
        // particular when a doctrine entity is modified.
        // But invalidate only current module files instead of resetting entire
        // opcache to avoid jit segfaults on multiple upgrades with apache.
        $this->getManageModuleAndResources()->clearCaches($this->modulePath());
    }

    public function getManageModuleAndResources(): \Common\ManageModuleAndResources
    {
        require_once __DIR__ . '/ManageModuleAndResources.php';
        $services = $this->getServiceLocator();
        return new \Common\ManageModuleAndResources($services);
    }

    public function checkAllResourcesToInstall(): bool
    {
        $installResources = $this->getManageModuleAndResources();
        return $installResources->checkAllResources(static::NAMESPACE);
    }

    /**
     * @return self
     */
    public function installAllResources(): self
    {
        $installResources = $this->getManageModuleAndResources();
        $installResources->createAllResources(static::NAMESPACE);
        return $this;
    }

    /**
     * @todo Uninstall all resources is not implemented currently.
     */
    public function uninstallAllResources(): self
    {
        $manageModuleAndResources = $this->getManageModuleAndResources();
        $manageModuleAndResources->deleteAllResources(static::NAMESPACE);
        return $this;
    }

    /**
     * Failed-submit config form preserved across
     * handleConfigForm()/getConfigForm() so per-field error messages render
     * inline in the same request.
     *
     * @var \Laminas\Form\Form|null
     */
    protected $invalidConfigForm;

    public function getConfigForm(PhpRenderer $renderer)
    {
        return $this->getConfigFormAuto($renderer);
    }

    protected function getConfigFormAuto(PhpRenderer $renderer): ?string
    {
        $services = $this->getServiceLocator();

        $formManager = $services->get('FormElementManager');
        $formClass = static::NAMESPACE . '\Form\ConfigForm';
        if (!$formManager->has($formClass)) {
            return null;
        }

        // Simplify config of modules.
        $renderer->ckEditor();

        $settings = $services->get('Omeka\Settings');

        $this->initDataToPopulate($settings, 'config');
        $data = $this->prepareDataToPopulate($settings, 'config');
        if ($data === null) {
            return null;
        }

        if ($this->invalidConfigForm) {
            // Reuse the validated, failing form so per-field error messages
            // remain attached and render inline via formCollection().
            $form = $this->invalidConfigForm;
        } else {
            $form = $formManager->get($formClass);
            $form->init();
            $form->setData($data);
        }

        // Never render a stored secret back to the browser: blank the field and
        // hint that a value is set. The value is restored on save when left
        // empty (@see handleConfigFormAuto()).
        $this->blankSecretFields($form, $settings);

        $form->prepare();

        $helpers = $renderer->getHelperPluginManager();

        // A form may declare a tabbed layout via the option "element_tabs"
        // (each element/fieldset carries a "tab" option). This is independent
        // from "element_groups", which render as sections (possibly nested
        // inside a tab). No custom getConfigForm() is needed.
        if ($form->getOption('element_tabs') && $helpers->has('formTabs')) {
            return $renderer->formTabs($form);
        }

        // When the form declares element groups, render them as sections via
        // the dedicated helper, since the default formCollection() ignores the
        // "element_groups" option.
        if ($form->getOption('element_groups')) {
            // The nested renderer keeps the fieldsets that are a real group of
            // values, unlike the core one that flattens them.
            foreach (['formCollectionElementGroupsNested', 'formCollectionElementGroups'] as $helper) {
                // The nested renderer extends the core one, added in Omeka S 4.
                if ($helpers->has($helper)
                    && class_exists(\Omeka\Form\View\Helper\FormCollectionElementGroups::class)
                ) {
                    return $renderer->$helper($form);
                }
            }
        }

        return $renderer->formCollection($form);
    }

    /**
     * Load the asset adding the "Apply" button to the config form, so the
     * settings can be saved while staying on the form. To be called from any
     * getConfigForm() that does not rely on getConfigFormAuto().
     */
    protected function appendConfigApplyAsset(PhpRenderer $renderer): void
    {
        $renderer->headScript()
            ->appendScript(sprintf('var CommonConfigApply = %s;', json_encode(['label' => $renderer->translate('Apply')])))
            ->appendFile($renderer->assetUrl('js/common-config-apply.js', 'Common'));
    }

    public function handleConfigForm(AbstractController $controller)
    {
        if (!$this->handleConfigFormAuto($controller)) {
            return false;
        }
        $this->redirectToConfigFormOnApply($controller);
        return true;
    }

    /**
     * Stay on the config form when the user clicked "Apply" instead of
     * "Submit". Core ModuleController always redirects to the module list on
     * success, so a direct redirect to the configure action is sent and the
     * core response is short-circuited. The flash messages added during the
     * submit (notices, dispatched job links, etc.) survive the redirect and are
     * displayed on the reloaded form. Does nothing on a standard submit.
     */
    protected function redirectToConfigFormOnApply(AbstractController $controller): void
    {
        $request = $controller->getRequest();
        if (!$request->isPost() || !$request->getPost('apply')) {
            return;
        }

        $controller->messenger()->addSuccess('The module was successfully configured'); // @translate

        $options = ['query' => ['id' => static::NAMESPACE]];
        $fragment = (string) $request->getPost('apply_fragment');
        if ($fragment !== '') {
            $options['fragment'] = $fragment;
        }
        $url = $controller->url()->fromRoute(null, ['action' => 'configure'], $options, true);

        $response = $controller->getResponse();
        $response->setStatusCode(302);
        $response->getHeaders()->addHeaderLine('Location', $url);
        $response->send();
        exit;
    }

    protected function handleConfigFormAuto(AbstractController $controller): bool
    {
        $defaultSettings = $this->getModuleConfig('config');
        if (!$defaultSettings) {
            return true;
        }

        $services = $this->getServiceLocator();
        $formManager = $services->get('FormElementManager');
        $formClass = static::NAMESPACE . '\Form\ConfigForm';
        if (!$formManager->has($formClass)) {
            return true;
        }

        $params = $controller->getRequest()->getPost();

        $form = $formManager->get($formClass);
        $form->init();
        $form->setData($params);
        if (!$form->isValid()) {
            // Stash the failed form so getConfigFormAuto() can reuse it in the
            // same request and render per-field errors inline; keep the flash
            // messages for the page-level message strip.
            $this->invalidConfigForm = $form;
            $controller->messenger()->addFormErrors($form);
            return false;
        }

        $params = $form->getData();

        $settings = $services->get('Omeka\Settings');
        $params = array_intersect_key($params, $defaultSettings);
        // Encrypt secret fields, keep the current value on empty submission, or
        // clear it when the companion "{name}_remove" checkbox is checked.
        $params = $this->applySecretFields($form, $params, $controller->getRequest()->getPost()->toArray());
        foreach ($params as $name => $value) {
            $settings->set($name, $value);
        }
        return true;
    }

    /**
     * Names of the Secret form elements (top-level), matching setting keys.
     *
     * @param \Laminas\Form\Form $form
     */
    protected function secretElementNames($form): array
    {
        $names = [];
        foreach ($form->getElements() as $element) {
            if ($element instanceof \Common\Form\Element\Secret) {
                $names[] = $element->getName();
            }
        }
        return $names;
    }

    /**
     * Blank Secret fields before rendering, so the ciphertext stored at rest is
     * never echoed; add a placeholder when a value is already set.
     *
     * @param \Laminas\Form\Form $form
     * @param \Omeka\Settings\Settings $settings
     */
    protected function blankSecretFields($form, $settings): void
    {
        $names = $this->secretElementNames($form);
        if (!$names) {
            return;
        }
        $translator = $this->getServiceLocator()->get('MvcTranslator');
        foreach ($names as $name) {
            $element = $form->get($name);
            $element->setValue('');
            if ((string) $settings->get($name, '') !== '') {
                // Drives the inline "remove" control of the Secret view helper.
                $element->setOption('has_value', true);
                if (!$element->getAttribute('placeholder')) {
                    $element->setAttribute('placeholder', $translator->translate('Leave empty to keep the current value')); // @translate
                }
            }
        }
    }

    /**
     * Apply the secret fields rules before saving:
     * - the companion checkbox "{name}_remove" is checked: clear the value;
     * - the submission is empty: keep the current stored value;
     * - otherwise: encrypt the submitted value.
     *
     * An empty field is ambiguous (untouched vs. cleared), so an explicit
     * checkbox carries the "clear" intent; without it, an empty field never
     * wipes the stored secret when the config form is saved.
     *
     * @param \Laminas\Form\Form $form
     */
    protected function applySecretFields($form, array $params, array $post): array
    {
        $names = $this->secretElementNames($form);
        if (!$names) {
            return $params;
        }
        $cipher = $this->getServiceLocator()->get('Omeka\Cipher');
        foreach ($names as $name) {
            if (!empty($post[$name . '_remove'])) {
                $params[$name] = '';
            } elseif (!array_key_exists($name, $params) || (string) $params[$name] === '') {
                unset($params[$name]);
            } else {
                $params[$name] = $cipher->encrypt((string) $params[$name]);
            }
        }
        return $params;
    }

    public function handleMainSettings(Event $event): void
    {
        $this->handleAnySettings($event, 'settings');
    }

    public function handleSiteSettings(Event $event): void
    {
        $this->handleAnySettings($event, 'site_settings');
    }

    public function handleUserSettings(Event $event): void
    {
        $services = $this->getServiceLocator();
        /** @var \Omeka\Mvc\Status $status */
        $status = $services->get('Omeka\Status');
        // Does not manage the public user form of module Guest.
        if ($status->isAdminRequest()) {
            /** @var \Laminas\Router\Http\RouteMatch $routeMatch */
            $routeMatch = $status->getRouteMatch();
            if (!in_array($routeMatch->getParam('controller'), ['Omeka\Controller\Admin\User', 'user'])) {
                return;
            }
            $this->handleAnySettings($event, 'user_settings');
        }
    }

    protected function modulePath(): string
    {
        return dirname((new \ReflectionClass(static::class))->getFileName());
    }

    protected function preInstall(): void
    {
        // To be overridden. Automatically run on install.
    }

    protected function postInstall(): void
    {
        // To be overridden. Automatically run on install.
        $this->postInstallAuto();
    }

    protected function postInstallAuto(): void
    {
        $filepath = $this->modulePath() . '/data/scripts/install.php';
        if ($this->isFileReadable($filepath)) {
            // Required for the file install.
            /** @var \Laminas\ServiceManager\ServiceLocatorInterface $services */
            $services = $this->getServiceLocator();
            require $filepath;
        }
    }

    protected function preUninstall(): void
    {
        // To be overridden. Automatically run on uninstall.
    }

    protected function postUninstall(): void
    {
        // To be overridden. Automatically run on uninstall.
        $this->postUninstallAuto();
    }

    protected function postUninstallAuto(): void
    {
        $filepath = $this->modulePath() . '/data/scripts/uninstall.php';
        if ($this->isFileReadable($filepath)) {
            // Required for the file uninstall.
            /** @var \Laminas\ServiceManager\ServiceLocatorInterface $services */
            $services = $this->getServiceLocator();
            require $filepath;
        }
    }

    protected function preUpgrade(?string $oldVersion, ?string $newVersion): void
    {
        // To be overridden. Automatically run on upgrade.
    }

    protected function postUpgrade(?string $oldVersion, ?string $newVersion): void
    {
        // To be overridden. Automatically run on upgrade.
        $this->postUpgradeAuto($oldVersion, $newVersion);
    }

    protected function postUpgradeAuto(?string $oldVersion, ?string $newVersion): void
    {
        $filepath = $this->modulePath() . '/data/scripts/upgrade.php';
        if ($this->isFileReadable($filepath)) {
            // Required for the file upgrade.
            /** @var \Laminas\ServiceManager\ServiceLocatorInterface $services */
            $services = $this->getServiceLocator();
            // For compatibility with old upgrade files.
            $this->initTranslations();
            require $filepath;
        }
    }

    /**
     * Init translations during install and upgrade, when the config is not included early.
     *
     * @fixme The translation are currently not included here (earlier event and factory)
     */
    protected function initTranslations(): self
    {
        // Include translations early for translatable settings and messages.
        $conf = $this->getConfig();
        if (!isset($conf['translator']['translation_file_patterns'])
            || !is_array($conf['translator']['translation_file_patterns'])
        ) {
            return $this;
        }

        $services = $this->getServiceLocator();

        /**
         * @var \Laminas\I18n\Translator\TranslatorInterface $translator
         * @var \Laminas\I18n\Translator\Translator $delegatedTranslator
         */
        $translator = $services->get(TranslatorInterface::class);
        $delegatedTranslator = $translator->getDelegatedTranslator();
        foreach ($conf['translator']['translation_file_patterns'] as $translationFilePattern) {
            $delegatedTranslator->addTranslationFilePattern(
                $translationFilePattern['type'],
                $translationFilePattern['base_dir'],
                $translationFilePattern['pattern'],
                $translationFilePattern['text_domain'] ?? 'default',
            );
        }

        return $this;
    }

    /**
     * Check if new tables can be installed and remove empty existing tables.
     *
     * If a new table exists and is empty, it is removed, because it is probably
     * related to a broken installation.
     */
    protected function checkNewTablesFromFile(string $filepath): bool
    {
        if (!$this->isFileReadable($filepath)) {
            return true;
        }

        /** @var \Doctrine\DBAL\Connection $connection */
        $services = $this->getServiceLocator();
        $connection = $services->get('Omeka\Connection');

        // Get the list of all tables.
        $tables = $connection->executeQuery('SHOW TABLES;')->fetchFirstColumn();

        $dropTables = [];

        // Use single statements for execution.
        // See core commit #2689ce92f.
        $sql = file_get_contents($filepath);
        $sqls = array_filter(array_map('trim', explode(";\n", $sql)));
        foreach ($sqls as $sql) {
            if (mb_strtoupper(mb_substr($sql, 0, 13)) !== 'CREATE TABLE ') {
                continue;
            }
            $table = trim(strtok(mb_substr($sql, 13), '('), "\"`' \n\r\t\v\0");
            if (!in_array($table, $tables)) {
                continue;
            }
            $result = $connection->executeQuery("SELECT * FROM `$table` LIMIT 1;")->fetchOne();
            if ($result !== false) {
                return false;
            }
            $dropTables[] = $table;
        }

        if (count($dropTables)) {
            // No check: if a table cannot be removed, an exception will be
            // thrown later.
            // DBAL executeStatement() may not run multiple statements, so
            // SET FOREIGN_KEY_CHECKS and DROP TABLE must be sent separately.
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0;');
            foreach ($dropTables as $table) {
                $connection->executeStatement("DROP TABLE `$table`;");
            }
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1;');

            $message = new PsrMessage(
                'The module removed tables "{tables}" from a previous broken install.', // @translate
                ['tables' => implode('", "', $dropTables)]
            );
            $messenger = $services->get('ControllerPluginManager')->get('messenger');
            $messenger->addWarning($message);
        }

        return true;
    }

    /**
     * Execute a sql from a file.
     *
     * @param string $filepath
     * @return int|null
     */
    protected function execSqlFromFile(string $filepath): ?int
    {
        if (!$this->isFileReadable($filepath)) {
            return null;
        }

        /** @var \Doctrine\DBAL\Connection $connection */
        $services = $this->getServiceLocator();
        $connection = $services->get('Omeka\Connection');

        // Use single statements for execution.
        // See core commit #2689ce92f.
        $sql = file_get_contents($filepath);
        $sqls = array_filter(array_map('trim', explode(";\n", $sql)));
        $result = null;
        foreach ($sqls as $sql) {
            $result = $connection->executeStatement($sql);
        }

        return $result;
    }

    /**
     * Set, delete or update settings of the config of a module.
     *
     * @param string $process
     * @param array $values Values to use when process is update.
     * @return self
     */
    protected function manageConfig(string $process, array $values = []): self
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        return $this->manageAnySettings($settings, 'config', $process, $values);
    }

    /**
     * Set, delete or update main settings.
     *
     * @param string $process
     * @param array $values Values to use when process is update.
     * @return self
     */
    protected function manageMainSettings(string $process, array $values = []): self
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        return $this->manageAnySettings($settings, 'settings', $process, $values);
    }

    /**
     * Set, delete or update settings of all sites.
     *
     * @param string $process
     * @param array $values Values to use when process is update, by site id.
     * @return self
     */
    protected function manageSiteSettings(string $process, array $values = []): self
    {
        return $this->manageTargetSettings('site_settings', 'Omeka\Settings\Site', 'sites', $process, $values);
    }

    /**
     * Set, delete or update settings of all users.
     *
     * @param string $process
     * @param array $values Values to use when process is update, by user id.
     * @return self
     */
    protected function manageUserSettings(string $process, array $values = []): self
    {
        return $this->manageTargetSettings('user_settings', 'Omeka\Settings\User', 'users', $process, $values);
    }

    /**
     * Set, delete or update settings for all targets (sites or users).
     *
     * For install and uninstall, batch SQL is used to avoid N×M individual
     * queries (N targets × M settings). For update, per-target logic is kept
     * because values differ by target.
     *
     * @param string $settingsType
     * @param string $settingsService
     * @param string $resourceName
     * @param string $process
     * @param array $values Values to use when process is update, by target id.
     * @return self
     */
    protected function manageTargetSettings(
        string $settingsType,
        string $settingsService,
        string $resourceName,
        string $process,
        array $values = []
    ): self {
        $defaultSettings = $this->getModuleConfig($settingsType);
        if (!$defaultSettings) {
            return $this;
        }

        $services = $this->getServiceLocator();

        // Use batch SQL for install/uninstall to avoid N×M individual queries.
        if ($process === 'uninstall') {
            /** @var \Doctrine\DBAL\Connection $connection */
            $connection = $services->get('Omeka\Connection');
            $table = $resourceName === 'sites' ? 'site_setting' : 'user_setting';
            $settingNames = array_keys($defaultSettings);
            if ($settingNames) {
                $placeholders = implode(', ', array_fill(0, count($settingNames), '?'));
                $connection->executeStatement(
                    "DELETE FROM `$table` WHERE `id` IN ($placeholders)",
                    $settingNames
                );
            }
            return $this;
        }

        if ($process === 'install') {
            /** @var \Doctrine\DBAL\Connection $connection */
            $connection = $services->get('Omeka\Connection');
            $table = $resourceName === 'sites' ? 'site_setting' : 'user_setting';
            $targetColumn = $resourceName === 'sites' ? 'site_id' : 'user_id';
            $targetTable = $resourceName === 'sites' ? '`site`' : '`user`';
            $translator = $services->get(TranslatorInterface::class);
            foreach ($defaultSettings as $name => $value) {
                $value = $this->isSettingTranslatable($settingsType, $name)
                    ? $translator->translate($value) : $value;
                // INSERT IGNORE keeps the install idempotent: a previous broken
                // install may have left some settings, and a duplicate primary
                // key (id, target) must not abort the process nor overwrite an
                // existing value.
                $connection->executeStatement(
                    "INSERT IGNORE INTO `$table` (`id`, `$targetColumn`, `value`)"
                        . " SELECT ?, `id`, ? FROM $targetTable",
                    [$name, json_encode($value)]
                );
            }
            return $this;
        }

        // For "update", keep per-target logic since values differ by target.
        $settings = $services->get($settingsService);
        $api = $services->get('Omeka\ApiManager');
        $ids = $api->search($resourceName, [], ['returnScalar' => 'id'])->getContent();
        foreach ($ids as $id) {
            $this->manageAnySettings(
                $settings,
                $settingsType,
                $process,
                $values[$id] ?? [],
                (int) $id
            );
        }
        return $this;
    }

    /**
     * Set, delete or update all settings of a specific type.
     *
     * It processes main settings, or one site, or one user.
     *
     * @param SettingsInterface $settings
     * @param string $settingsType
     * @param string $process "install", "uninstall", "update".
     * @param array $values
     * @param int|null $targetId
     * @return $this;
     */
    protected function manageAnySettings(
        SettingsInterface $settings,
        string $settingsType,
        string $process,
        array $values = [],
        ?int $targetId = null
    ): self {
        $defaultSettings = $this->getModuleConfig($settingsType);
        if (!$defaultSettings) {
            return $this;
        }

        $translator = $this->getServiceLocator()->get(TranslatorInterface::class);

        // This check avoids to force the target id with setTargetId() for next
        // processing, so it keeps the target id managed by omeka.
        if ($targetId && $settings instanceof AbstractTargetSettings) {
            foreach ($defaultSettings as $name => $value) {
                switch ($process) {
                    case 'install':
                        $settings->set(
                            $name,
                            $this->isSettingTranslatable($settingsType, $name) ? $translator->translate($value) : $value,
                            $targetId
                        );
                        break;
                    case 'uninstall':
                        $settings->delete($name, $targetId);
                        break;
                    case 'update':
                        if (array_key_exists($name, $values)) {
                            $settings->set(
                                $name,
                                $this->isSettingTranslatable($settingsType, $name) ? $translator->translate($values[$name]) : $values[$name],
                                $targetId
                            );
                        }
                        break;
                }
            }

            return $this;
        }

        foreach ($defaultSettings as $name => $value) {
            switch ($process) {
                case 'install':
                    $settings->set(
                        $name,
                        $this->isSettingTranslatable($settingsType, $name) ? $translator->translate($value) : $value
                    );
                    break;
                case 'uninstall':
                    $settings->delete($name);
                    break;
                case 'update':
                    if (array_key_exists($name, $values)) {
                        $settings->set(
                            $name,
                            $this->isSettingTranslatable($settingsType, $name) ? $translator->translate($values[$name]) : $values[$name]
                        );
                    }
                    break;
            }
        }

        return $this;
    }

    /**
     * Prepare a settings fieldset.
     *
     * @param Event $event
     * @param string $settingsType
     * @return \Laminas\Form\Fieldset|null
     */
    protected function handleAnySettings(Event $event, string $settingsType): ?\Laminas\Form\Fieldset
    {
        global $globalNext;

        $services = $this->getServiceLocator();
        $formElementManager = $services->get('FormElementManager');

        // TODO Check fieldsets in the config of the module.
        $settingFieldsets = [
            // 'config' => static::NAMESPACE . '\Form\ConfigForm',
            'settings' => static::NAMESPACE . '\Form\SettingsFieldset',
            'site_settings' => static::NAMESPACE . '\Form\SiteSettingsFieldset',
            'user_settings' => static::NAMESPACE . '\Form\UserSettingsFieldset',
        ];
        if (!isset($settingFieldsets[$settingsType])
            || !$formElementManager->has($settingFieldsets[$settingsType])
        ) {
            return null;
        }

        $settingsTypes = [
            // 'config' => 'Omeka\Settings',
            'settings' => 'Omeka\Settings',
            'site_settings' => 'Omeka\Settings\Site',
            'user_settings' => 'Omeka\Settings\User',
        ];

        $settings = $services->get($settingsTypes[$settingsType]);

        switch ($settingsType) {
            case 'settings':
                $id = null;
                break;
            case 'site_settings':
                $site = $services->get('ControllerPluginManager')->get('currentSite');
                $id = $site()->id();
                break;
            case 'user_settings':
                /** @var \Laminas\Router\Http\RouteMatch $routeMatch */
                $routeMatch = $services->get('Application')->getMvcEvent()->getRouteMatch();
                $id = (int) $routeMatch->getParam('id');
                break;
            default:
                return null;
        }

        // Simplify config of settings.
        if (empty($globalNext)) {
            $globalNext = true;
            $ckEditorHelper = $services->get('ViewHelperManager')->get('ckEditor');
            $ckEditorHelper();
        }

        // Allow to use a form without an id, for example to create a user.
        if ($settingsType !== 'settings' && !$id) {
            $data = [];
        } else {
            $this->initDataToPopulate($settings, $settingsType, $id);
            $data = $this->prepareDataToPopulate($settings, $settingsType, $id);
            if ($data === null) {
                return null;
            }
        }

        $space = strtolower(static::NAMESPACE);

        /**
         * @var \Laminas\Form\Fieldset $fieldset
         * @var \Laminas\Form\Form $form
         */
        $fieldset = $formElementManager->get($settingFieldsets[$settingsType]);
        $fieldset->setName($space);
        $form = $event->getTarget();

        // Keep the secret elements of the module, since the elements of all
        // the modules may be merged in the same form below.
        $secretElements = array_filter(
            $fieldset->getElements(),
            fn ($element) => $element instanceof \Common\Form\Element\Secret
        );

        // In Omeka S v4, settings  are no more managed with fieldsets, but with
        // "element groups", to de-correlate setting storage and display.

        // Handle form loading.
        // There are default element groups:
        // - Settings:
        //   - general
        //   - security
        // - Site settings:
        //   - general
        //   - language
        //   - browse
        //   - show
        //   - search
        // - User settings: fieldsets "user-information"; "user-settings", "change-password"
        // and "edit-keys" are kept, but groups are added to fieldset "user-settings":
        //   - columns
        //   - browse_defaults
        // There are two possibilities to manage module features in settings:
        // - make each module a group
        // - or create new groups for each set of features: resource metadata,
        // site and pages params, viewers, contributions, public browse, public
        // resource, jobs to run…
        // The second way is more readable for admin, but in most of the cases,
        // features are very different, so there will be a group by module
        // anyway. Similar to module config, but config is not end-user friendly
        // (multiple pages).
        // So for now, let each module choose during upgrade to v4.
        // Nevertheless, to use group feature smartly, it is recommended to use
        // a generic list of groups similar to the site settings ones.
        // Maybe sub-groups may be interesting, but not possible for now.
        // In practice, there is a new option to set in each fieldset the group
        // where params are displayed.

        // TODO Move main params to site settings and user settings.

        // Merge module groups into form groups, then optionally reorder. A
        // fieldset can declare an "element_groups_order" option as an ordered
        // list of group keys (own groups and core ones); listed keys come first
        // in that exact order, unlisted keys keep their original relative order
        // at the end.
        $fieldsetElementGroups = $fieldset->getOption('element_groups');
        if ($fieldsetElementGroups) {
            $merged = array_merge($form->getOption('element_groups') ?: [], $fieldsetElementGroups);
            $order = $fieldset->getOption('element_groups_order');
            if (is_array($order) && $order) {
                $ordered = [];
                foreach ($order as $key) {
                    if (array_key_exists($key, $merged)) {
                        $ordered[$key] = $merged[$key];
                    }
                }
                foreach ($merged as $key => $label) {
                    if (!array_key_exists($key, $ordered)) {
                        $ordered[$key] = $label;
                    }
                }
                $merged = $ordered;
            }
            $form->setOption('element_groups', $merged);
        }

        // The user view is managed differently.
        if ($settingsType === 'user_settings') {
            // This process allows to save first level elements automatically.
            // @see \Omeka\Controller\Admin\UserController::editAction()
            $formFieldset = $form->get('user-settings');
            foreach ($fieldset->getFieldsets() as $subFieldset) {
                $formFieldset->add($subFieldset);
            }
            foreach ($fieldset->getElements() as $element) {
                $formFieldset->add($element);
            }
            $formFieldset->populateValues($data);
            $fieldset = $formFieldset;
            $secretPostKey = 'user-settings';
        } else {
            // Allow to save data and to manage modules compatible with
            // Omeka S v3 and v4.
            //
            // In Omeka S v4, settings are no more de-nested, next to the new
            // "element group" feature, where default elements are attached
            // directly to the main form with a fake fieldset (not managed by
            // laminas), without using the formCollection() option.
            // So un-de-nested params are checked, but no more automatically
            // saved.
            // And when data is populated, it is not possible to determinate
            // directly if the form is valid or not as a whole, because the
            // check is done after the filling inside the controller.
            // To manage this new feature, either remove fieldsets and attach
            // elements directly to the form, either save elements via event
            // "view.browse.before", where the form is available.
            // This second way is simpler to manage modules compatible with
            // Omeka S v3 and v4, but it is not possible because there is a
            // redirect in the controller when post is successfull.
            // So append all elements and sub-fieldsets on the root of the form.
            if (version_compare(\Omeka\Module::VERSION, '4', '<')) {
                $form->add($fieldset);
                $form->get($space)->populateValues($data);
                $secretPostKey = $space;
            } else {
                foreach ($fieldset->getFieldsets() as $subFieldset) {
                    $form->add($subFieldset);
                }
                foreach ($fieldset->getElements() as $element) {
                    $form->add($element);
                }
                $form->populateValues($data);
                $fieldset = $form;
                $secretPostKey = null;
            }
        }

        $this->prepareSecretSettings($secretElements, $data, $secretPostKey);

        return $fieldset;
    }

    /**
     * Prepare the secret elements of a settings fieldset.
     *
     * The core controllers save the settings forms directly, without event, so
     * each secret element filters its own value: it is encrypted, the stored
     * value is kept when the submission is empty, and it is cleared when the
     * companion checkbox "{name}_remove" is checked. The stored value is never
     * rendered.
     * @see \Common\Form\Element\Secret::filterSecret()
     *
     * @param \Common\Form\Element\Secret[] $elements
     * @param string|null $postKey Key of the fieldset in the post, if any.
     */
    protected function prepareSecretSettings(array $elements, array $data, ?string $postKey): void
    {
        if (!$elements) {
            return;
        }

        $services = $this->getServiceLocator();
        $cipher = $services->get('Omeka\Cipher');
        $request = $services->get('Request');
        $post = $request instanceof \Laminas\Http\Request ? $request->getPost()->toArray() : [];
        if ($postKey !== null) {
            $post = $post[$postKey] ?? [];
        }

        foreach ($elements as $element) {
            $name = $element->getName();
            $stored = (string) ($data[$name] ?? '');
            $element
                ->setOption('secret_cipher', $cipher)
                ->setOption('secret_stored', $stored)
                ->setOption('secret_remove', !empty($post[$name . '_remove']))
                // Drives the inline "remove" control of the view helper.
                ->setOption('has_value', $stored !== '')
                ->setValue('');
        }
    }

    /**
     * Initialize each original settings, if not ready.
     *
     * If the default settings were never registered, it means an incomplete
     * config, install or upgrade, or a new site or a new user. In all cases,
     * check it and save default value first.
     *
     * @param SettingsInterface $settings
     * @param string $settingsType
     * @param int|null $id Site id or user id.
     * @param bool True if processed.
     */
    protected function initDataToPopulate(SettingsInterface $settings, string $settingsType, ?int $id = null): bool
    {
        // This method is not in the interface, but is set for config, site and
        // user settings.
        if (!method_exists($settings, 'getTableName')) {
            return false;
        }

        $defaultSettings = $this->getModuleConfig($settingsType);
        if (!$defaultSettings) {
            return false;
        }

        /** @var \Doctrine\DBAL\Connection $connection */
        $services = $this->getServiceLocator();
        $connection = $services->get('Omeka\Connection');
        if ($id) {
            if (!method_exists($settings, 'getTargetIdColumnName')) {
                return false;
            }
            $sql = sprintf('SELECT id, value FROM %s WHERE %s = :target_id', $settings->getTableName(), $settings->getTargetIdColumnName());
            $stmt = $connection->executeQuery($sql, ['target_id' => $id]);
        } else {
            $sql = sprintf('SELECT id, value FROM %s', $settings->getTableName());
            $stmt = $connection->executeQuery($sql);
        }

        $translator = $services->get(TranslatorInterface::class);

        $currentSettings = $stmt->fetchAllKeyValue();

        // This check fix the issues with multi-valued fields, where it was not
        // possible if an config was set by the user or by the module.
        // Check for first time init: when present, the module has already been
        // initialized for this settings scope (config/site/user).
        // Array defaults (multi-checkbox, multi-select) are then owned by the
        // user (these fields submit no key when empty, so a missing row is
        // intentional, not "never set").
        // On first init, every default scalars and arrays are pushed and a
        // "sentinel" key allows to mark this scope as initialized.
        $sentinelKey = strtolower(static::NAMESPACE) . '_initialized_' . $settingsType;
        $isFirstInit = !array_key_exists($sentinelKey, $currentSettings);

        if (!$isFirstInit) {
            $defaultSettings = array_filter($defaultSettings, fn ($v) => !is_array($v));
        }

        $missingSettings = array_diff_key($defaultSettings, $currentSettings);

        foreach ($missingSettings as $name => $value) {
            $settings->set(
                $name,
                !is_array($value) && $this->isSettingTranslatable($settingsType, $name)
                    ? $translator->translate($value)
                    : $value
            );
        }

        if ($isFirstInit) {
            $settings->set($sentinelKey, '1');
        }

        return true;
    }

    /**
     * Prepare data for a form or a fieldset.
     *
     * To be overridden by module for specific keys.
     *
     * @todo Use form methods to populate.
     *
     * @param SettingsInterface $settings
     * @param string $settingsType
     * @param int|null $targetId
     * @return array|null
     */
    protected function prepareDataToPopulate(SettingsInterface $settings, string $settingsType, ?int $targetId = null): ?array
    {
        // TODO Explain this feature.
        // Use isset() instead of empty() to give the possibility to display a
        // specific form.
        $defaultSettings = $this->getModuleConfig($settingsType);
        if ($defaultSettings === null) {
            return null;
        }

        $data = [];

        // This check avoids to force the target id with setTargetId() for next
        // processing, so it keeps the target id managed by omeka.
        if ($targetId && $settings instanceof AbstractTargetSettings) {
            foreach ($defaultSettings as $name => $value) {
                $val = $settings->get($name, is_array($value) ? [] : null, $targetId);
                $data[$name] = $val;
            }
            return $data;
        }

        foreach ($defaultSettings as $name => $value) {
            $val = $settings->get($name, is_array($value) ? [] : null);
            $data[$name] = $val;
        }
        return $data;
    }

    /**
     * Check if a setting is translatable.
     *
     * The method should be overridden to match settings names.
     *
     * @todo Manage the comment "// @translate" in config automatically.
     */
    protected function isSettingTranslatable(string $settingsType, string $name): bool
    {
        return false;
    }

    /**
     * Check if the current process is a background one.
     *
     * The library to get status manages only admin, site or api requests.
     * A background process is none of them.
     */
    protected function isBackgroundProcess(): bool
    {
        // Warning: there is a matched route ("site") for backend processes.
        /** @var \Omeka\Mvc\Status $status */
        $status = $this->getServiceLocator()->get('Omeka\Status');
        return !$status->isSiteRequest()
            && !$status->isAdminRequest()
            && !$status->isApiRequest()
            && (!method_exists($status, 'isKeyauthRequest') || !$status->isKeyauthRequest());
    }

    /**
     * Check if the module has dependencies.
     *
     * @return bool
     */
    protected function checkDependencies(): bool
    {
        return empty($this->dependencies)
            || $this->areModulesActive($this->dependencies);
    }

    /**
     * Throw an exception when external assets declared in composer.json miss.
     *
     * @throws ModuleCannotInstallException
     */
    protected function checkExternalAssets(): void
    {
        $missingAssets = $this->missingExternalAssets();
        if (!$missingAssets) {
            return;
        }
        $message = new PsrMessage(
            'Some libraries should be installed: use the release zip of the module or run "composer install --no-dev" in its directory. Missing libraries: {libraries}.', // @translate
            ['libraries' => implode(', ', $missingAssets)]
        );
        $translator = $this->getServiceLocator()->get(TranslatorInterface::class);
        throw new ModuleCannotInstallException((string) $message->setTranslator($translator));
    }

    /**
     * List the external assets declared in composer.json that are missing.
     *
     * The assets are declared in the key "extra.external-assets", managed by
     * the composer plugin sempia/external-assets. A destination ending with "/"
     * is a directory that should not be empty, else it is a file.
     *
     * @return string[] Missing destinations, relative to the module directory.
     */
    protected function missingExternalAssets(): array
    {
        $modulePath = $this->modulePath();
        $filepath = $modulePath . '/composer.json';
        if (!$this->isFileReadable($filepath)) {
            return [];
        }

        $composer = json_decode((string) file_get_contents($filepath), true);
        $assets = $composer['extra']['external-assets'] ?? null;
        if (!$assets || !is_array($assets)) {
            return [];
        }

        $missing = [];
        foreach (array_keys($assets) as $destination) {
            $path = $modulePath . '/' . ltrim((string) $destination, '/');
            $exists = substr((string) $destination, -1) === '/'
                ? is_dir($path) && (new \FilesystemIterator($path))->valid()
                : is_file($path);
            if (!$exists) {
                $missing[] = rtrim((string) $destination, '/');
            }
        }
        return $missing;
    }

    /**
     * Check the version of a module and return a boolean or throw an exception.
     *
     * @throws \Omeka\Module\Exception\ModuleCannotInstallException
     */
    protected function checkModuleAvailability(string $moduleName, ?string $version = null, bool $required = false, bool $exception = false): bool
    {
        $services = $this->getServiceLocator();
        $module = $services->get('Omeka\ModuleManager')->getModule($moduleName);
        if (!$module || !$this->isModuleActive($moduleName)) {
            if (!$required) {
                return true;
            }
            if (!$exception) {
                return false;
            }
            // Else throw message below (required module with a version or not).
        } elseif (!$version || version_compare($module->getIni('version') ?? '', $version, '>=')) {
            return true;
        } elseif (!$exception) {
            return false;
        }
        $translator = $services->get(TranslatorInterface::class);
        if ($version) {
            $message = new PsrMessage(
                'This module requires the module "{module}", version {version} or above.', // @translate
                ['module' => $moduleName, 'version' => $version]
            );
        } else {
            $message = new PsrMessage(
                'This module requires the module "{module}".', // @translate
                ['module' => $moduleName]
            );
        }
        throw new ModuleCannotInstallException((string) $message->setTranslator($translator));
    }

    /**
     * Check if a module is active and optionally its minimum version.
     */
    protected function checkModuleActiveVersion(string $module, ?string $version = null): bool
    {
        $services = $this->getServiceLocator();
        /** @var \Omeka\Module\Manager $moduleManager */
        $moduleManager = $services->get('Omeka\ModuleManager');
        $module = $moduleManager->getModule($module);
        if (!$module
            || $module->getState() !== ModuleManager::STATE_ACTIVE
        ) {
            return false;
        }

        if (!$version) {
            return true;
        }

        $moduleVersion = $module->getIni('version');
        return $moduleVersion
            && version_compare($moduleVersion, $version, '>=');
    }

    /**
     * Check if a module is installed, active or not.
     *
     * The module manager returns a module for any directory it finds, so the
     * sole presence of a module says nothing: an archive that was unzipped and
     * never installed, or a module with a broken ini, is returned like an
     * installed one. Only the state tells that the module was really installed,
     * so that its tables, its settings and its data are there, whether it is
     * currently enabled or not.
     */
    protected function isModuleInstalled(string $module): bool
    {
        $services = $this->getServiceLocator();
        /** @var \Omeka\Module\Manager $moduleManager */
        $moduleManager = $services->get('Omeka\ModuleManager');
        $module = $moduleManager->getModule($module);
        return $module
            && in_array($module->getState(), [
                ModuleManager::STATE_ACTIVE,
                ModuleManager::STATE_NOT_ACTIVE,
                ModuleManager::STATE_NEEDS_UPGRADE,
            ], true);
    }

    /**
     * Check the version of a module.
     */
    protected function isModuleVersionAtLeast(string $module, string $version): bool
    {
        $services = $this->getServiceLocator();
        /** @var \Omeka\Module\Manager $moduleManager */
        $moduleManager = $services->get('Omeka\ModuleManager');
        $module = $moduleManager->getModule($module);
        if (!$module) {
            return false;
        }

        $moduleVersion = $module->getIni('version');
        return $moduleVersion
            && version_compare($moduleVersion, $version, '>=');
    }

    /**
     * Check if a module is active.
     *
     * @param string $module
     * @return bool
     */
    protected function isModuleActive(string $module): bool
    {
        return $this->areModulesActive([$module]);
    }

    /**
     * Check if a list of modules are active.
     *
     * @param array $modules
     * @return bool
     */
    protected function areModulesActive(array $modules): bool
    {
        $services = $this->getServiceLocator();
        /** @var \Omeka\Module\Manager $moduleManager */
        $moduleManager = $services->get('Omeka\ModuleManager');
        foreach ($modules as $moduleName) {
            $module = $moduleManager->getModule($moduleName);
            if (!$module || $module->getState() !== ModuleManager::STATE_ACTIVE) {
                return false;
            }
        }
        return true;
    }

    /**
     * Disable a module.
     *
     * @param string $module
     * @return bool
     */
    protected function disableModule(string $module): bool
    {
        // Check if the module is enabled first to avoid an exception.
        if (!$this->isModuleActive($module)) {
            return true;
        }

        // Check if the user is a global admin to avoid right issues.
        $services = $this->getServiceLocator();
        $user = $services->get('Omeka\AuthenticationService')->getIdentity();
        if (!$user || $user->getRole() !== \Omeka\Permissions\Acl::ROLE_GLOBAL_ADMIN) {
            return false;
        }

        /** @var \Omeka\Module\Manager $moduleManager */
        $moduleManager = $services->get('Omeka\ModuleManager');
        $managedModule = $moduleManager->getModule($module);
        $moduleManager->deactivate($managedModule);

        $this->ensurePsrMessage();
        $message = new PsrMessage(
            'The module "{module}" was automatically deactivated because the dependencies are unavailable.', // @translate
            ['module' => $module]
        );
        $messenger = $services->get('ControllerPluginManager')->get('messenger');
        $messenger->addWarning($message);

        $logger = $services->get('Omeka\Logger');
        $logger->warn($message->getMessage(), $message->getContext());
        return true;
    }

    /**
     * Check or create the destination folder.
     *
     * Guarantees that new entries can be created inside the directory, not that
     * existing files can be overwritten: a file may belong to another user even
     * when the directory itself is writeable.
     *
     * When $protect is true, a "deny all" .htaccess is dropped in the directory
     * so it is not served directly by Apache. Filesystem access is unaffected.
     *
     * @param string $dirPath Absolute path of the directory to check.
     * @param bool $protect Deny direct web access to the directory.
     * @return string|null The dirpath if valid, else null.
     */
    /**
     * Allow media types and extensions missing in the whitelists of the core.
     *
     * Generally used on install, for the files managed by the module.
     */
    protected function allowMediaTypes(array $mediaTypes, array $extensions = []): bool
    {
        return \Common\Stdlib\MediaTypes::allow(
            $this->getServiceLocator()->get('Omeka\Settings'),
            $mediaTypes,
            $extensions
        );
    }

    protected function checkDestinationDir(string $dirPath, bool $protect = false): ?string
    {
        return $this->getServiceLocator()->get('Common\DirectoryManager')
            ->checkDestinationDir($dirPath, $protect);
    }

    /**
     * Remove a dir from filesystem.
     *
     * @param string $dirpath Absolute path.
     * @return bool
     */
    protected function rmDir(string $dirPath): bool
    {
        if (!file_exists($dirPath)) {
            return true;
        }
        if (strpos($dirPath, '/..') !== false || substr($dirPath, 0, 1) !== '/') {
            return false;
        }
        $files = array_diff(scandir($dirPath) ?: [], ['.', '..']);
        foreach ($files as $file) {
            $path = $dirPath . '/' . $file;
            if (is_dir($path)) {
                $this->rmDir($path);
            } else {
                unlink($path);
            }
        }
        return rmdir($dirPath);
    }

    /**
     * PsrMessage may not exist during install or update.
     */
    protected function ensurePsrMessage(): self
    {
        if (!class_exists('Common\Stdlib\PsrMessage', false)) {
            require_once __DIR__ . '/Stdlib/PsrMessage.php';
        }
        return $this;
    }

    /**
     * Get service config to protect navigation against missing routes.
     *
     * During module upgrades, routes defined by modules may not be available,
     * causing RuntimeException when navigation is rendered. This method returns
     * service config that modules can merge into their getServiceConfig() to
     * register a delegator that catches these errors.
     *
     * This is particularly useful when a module using TraitModule needs
     * protection during the upgrade of the Common module, when Common's services
     * are not yet fully available but TraitModule is loaded directly via
     * require_once.
     *
     * Usage in Module.php:
     * ```php
     * public function getServiceConfig(): array
     * {
     *     return $this->getNavigationProtectionServiceConfig();
     * }
     * ```
     *
     * Or merged with other config:
     * ```php
     * public function getServiceConfig(): array
     * {
     *     return array_merge_recursive(
     *         $this->getNavigationProtectionServiceConfig(),
     *         [
     *             'factories' => [
     *                 // other factories...
     *             ],
     *         ]
     *     );
     * }
     * ```
     *
     * @return array Service manager configuration array with delegator.
     */
    protected function getNavigationProtectionServiceConfig(): array
    {
        // TODO Add a version check when Omeka S integrates the fix (PR #xxxx):
        // if (version_compare(\Omeka\Module::VERSION, '4.x.x', '>=')) {
        //     return [];
        // }

        // Load the delegator class if not already loaded.
        // __DIR__ refers to the Common module directory since TraitModule.php
        // is located there.
        if (!class_exists('Common\Service\Delegator\NavigationTranslatorDelegatorFactory', false)) {
            $delegatorFile = __DIR__ . '/src/Service/Delegator/NavigationTranslatorDelegatorFactory.php';
            if (file_exists($delegatorFile)) {
                require_once $delegatorFile;
            } else {
                // Fallback: the module may be in a different location.
                return [];
            }
        }

        return [
            'delegators' => [
                'Omeka\Site\NavigationTranslator' => [
                    \Common\Service\Delegator\NavigationTranslatorDelegatorFactory::class,
                ],
            ],
        ];
    }
}
