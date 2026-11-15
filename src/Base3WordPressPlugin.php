<?php declare(strict_types=1);

namespace Base3\Base3WordPress;

use Base3\CoreFoundation\Api\IAssetResolver;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CoreFoundation\Api\IMvcView;
use Base3\CoreFoundation\Api\IPlugin;
use Base3\CoreFoundation\Api\IBase;
use Base3\CoreFoundation\Accesscontrol\Api\IAccesscontrol;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\ConfigValue\Api\IConfigValueResolver;
use Base3\Core\ConfigValue\Resolver\ConfigValueResolver;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Event\Api\IEventManager;
use Base3\Core\Event\EventManager;
use Base3\CoreFoundation\Language\Api\ILanguage;
use Base3\CoreFoundation\Session\Api\ISession;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\Core\Usermanager\UserCriterionEvaluator;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationAdministrationService;
use Base3\UiFoundation\Api\IAuthorizationAudienceAdministrationService;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use Base3\Base3WordPress\Authorization\WordPressAuthorizationService;
use Base3\Base3WordPress\Authorization\WordPressAuthorizationAdministrationService;
use Base3\Base3WordPress\Authorization\WordPressAudienceAdministrationService;
use Base3\Base3WordPress\Service\WordPressFeatureConfiguration;
use Base3\Base3WordPress\Service\WordPressGroupConfiguration;
use Base3\Base3WordPress\Service\WordPressAudienceEditor;
use Base3\Core\Worker\DelegateWorker;
use Base3\Base3WordPress\Adapter\WordPressAccesscontrol;
use Base3\Base3WordPress\Adapter\WordPressAssetResolver;
use Base3\Base3WordPress\Adapter\WordPressConfiguration;
use Base3\Base3WordPress\Adapter\WordPressDatabase;
use Base3\Base3WordPress\Adapter\WordPressFileStorageFactory;
use Base3\ClientStack\FileManager\FileUploadService;
use Base3\ClientStack\FileManager\FileManagerHttpService;
use Base3\CoreFoundation\Api\IRequest;
use Base3\Base3WordPress\Adapter\WordPressLanguage;
use Base3\Base3WordPress\Adapter\WordPressManagedFileStorageService;
use Base3\Base3WordPress\Adapter\WordPressMvcView;
use Base3\Base3WordPress\Adapter\WordPressSession;
use Base3\Base3WordPress\Adapter\WordPressTranslation;
use Base3\Base3WordPress\Adapter\WordPressUsermanager;
use Base3\ResourceFoundation\Api\IFileStorageFactory;
use Base3\ResourceFoundation\Api\IManagedFileStorageService;

/** Host-backed BASE3 service contracts; final runtime policies belong to the project module. */
final class Base3WordPressPlugin implements IPlugin, IBase {

	public function __construct(private readonly IContainer $container) {}

	public static function getName(): string { return 'base3wordpressplugin'; }

	public function init(): void {
		$c = $this->container;
		$c->set(self::getName(), $this, IContainer::SHARED)
			->set(IConfiguration::class, fn() => new WordPressConfiguration(), IContainer::SHARED)
			->set('configuration', IConfiguration::class, IContainer::ALIAS)
			->set(IDatabase::class, fn() => new WordPressDatabase(), IContainer::SHARED)
			->set('database', IDatabase::class, IContainer::ALIAS)
			->set(ISession::class, fn() => new WordPressSession(), IContainer::SHARED)
			->set('session', ISession::class, IContainer::ALIAS)
			->set(IAccesscontrol::class, fn() => new WordPressAccesscontrol(), IContainer::SHARED)
			->set('accesscontrol', IAccesscontrol::class, IContainer::ALIAS)
			->set(UserCriterionEvaluator::class, fn($c) => new UserCriterionEvaluator($c->get(IClassMap::class)), IContainer::SHARED)
			->set(WordPressFeatureConfiguration::class, fn($c) => new WordPressFeatureConfiguration(
				$c->get(ISettingsStore::class), $c->get(IClassMap::class), $c->get(UserCriterionEvaluator::class)
			), IContainer::SHARED)
			->set(WordPressGroupConfiguration::class, fn($c) => new WordPressGroupConfiguration(
				$c->get(ISettingsStore::class), $c->get(IClassMap::class),
				$c->get(UserCriterionEvaluator::class), $c->get(WordPressFeatureConfiguration::class)
			), IContainer::SHARED)
			->set(WordPressAudienceEditor::class, fn($c) => new WordPressAudienceEditor(
				$c->get(IClassMap::class), $c->get(UserCriterionEvaluator::class)
			), IContainer::SHARED)
			->set(IUsermanager::class, fn($c) => new WordPressUsermanager(
				$c->get(WordPressGroupConfiguration::class), $c->get(UserCriterionEvaluator::class)
			), IContainer::SHARED)
			->set(IAuthorizationService::class, fn($c) => new WordPressAuthorizationService(
				$c->get(IUsermanager::class), $c->get(WordPressFeatureConfiguration::class), $c->get(UserCriterionEvaluator::class)
			), IContainer::SHARED)
			->set(IAuthorizationAdministrationService::class, fn() => new WordPressAuthorizationAdministrationService(), IContainer::SHARED)
			->set(IAuthorizationAudienceAdministrationService::class, fn($c) => new WordPressAudienceAdministrationService(
				$c->get(IAuthorizationService::class), $c->get(IUsermanager::class),
				$c->get(WordPressGroupConfiguration::class), $c->get(WordPressFeatureConfiguration::class),
				$c->get(WordPressAudienceEditor::class)
			), IContainer::SHARED)
			->set('usermanager', IUsermanager::class, IContainer::ALIAS)
			->set(ILanguage::class, fn() => new WordPressLanguage(), IContainer::SHARED)
			->set(ITranslation::class, fn($c) => new WordPressTranslation($c->get(ILanguage::class), $c->get(IModuleRegistry::class)), IContainer::SHARED)
			->set(IMvcView::class, fn($c) => new WordPressMvcView($c->get(ILanguage::class), $c->get(IModuleRegistry::class)))
			->set('view', IMvcView::class, IContainer::ALIAS)
			->set(IAssetResolver::class, fn($c) => new WordPressAssetResolver($c->get(IModuleRegistry::class)), IContainer::SHARED)
			->set(IEventManager::class, fn() => new EventManager(), IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(IConfigValueResolver::class, fn($c) => new ConfigValueResolver($c->get(IClassMap::class)), IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(IFileStorageFactory::class, fn() => new WordPressFileStorageFactory(), IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(IManagedFileStorageService::class, fn($c) => new WordPressManagedFileStorageService($c->get(IFileStorageFactory::class)), IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(FileUploadService::class, fn($c) => new FileUploadService(
				$c->get(IManagedFileStorageService::class), DIR_LOCAL . 'filemanager-upload/'
			), IContainer::SHARED)
			->set(FileManagerHttpService::class, fn($c) => new FileManagerHttpService(
				$c->get(IManagedFileStorageService::class),
				$c->get(FileUploadService::class),
				$c->get(IRequest::class),
				$c->get(ITranslation::class)
			), IContainer::SHARED)
			->set('workers', fn($c) => [
				'Base3WordPress' => fn() => new DelegateWorker($c->get(IClassMap::class), $c->get(IConfiguration::class))
			], IContainer::SHARED | IContainer::NOOVERWRITE);
	}
}
