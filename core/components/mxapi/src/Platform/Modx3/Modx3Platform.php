<?php

namespace MxApi\Platform\Modx3;

use MODX\Revolution\modAccessNamespace;
use MODX\Revolution\modAccessPermission;
use MODX\Revolution\modNamespace;
use MODX\Revolution\modUser;
use MODX\Revolution\modUserGroup;
use MODX\Revolution\modUserProfile;
use MODX\Revolution\Processors\ProcessorResponse;
use MODX\Revolution\modX;
use MxApi\Core\Auth\ClientRepositoryInterface;
use MxApi\Core\Auth\TokenRepositoryInterface;
use MxApi\Core\Log\LogRepositoryInterface;
use MxApi\Core\Platform\PlatformInterface;
use MxApi\Core\Platform\PlatformUser;
use MxApi\Core\Platform\ProcessorResult;
use MxApi\Core\Security\SqlGuardStore;
use xPDO\xPDO;

/**
 * Реализация платформенного адаптера для MODX Revolution 3.
 *
 * Вторая реализация того же интерфейса, что и Modx2Platform в линии MODX 2:
 * ядро mxApi (MxApi\Core\*) обе версии видят одинаково. Отличия тройки —
 * namespaced-классы, xPDO 3 и отсутствие modX::fromJSON() — заканчиваются здесь.
 */
class Modx3Platform implements PlatformInterface
{
    /** @var modX */
    private $modx;

    /** @var TokenRepositoryInterface|null */
    private $tokenRepository;

    /** @var ClientRepositoryInterface|null */
    private $clientRepository;

    /** @var LogRepositoryInterface|null */
    private $logRepository;

    /** @var SqlGuardStore|null */
    private $guardStore;

    /** @var modUser|null Кэш объекта текущего пользователя. */
    private $runtimeUser;

    /** @var PlatformUser|null Кто выполняет запрос: нужен для повторной привязки после смены контекста. */
    private $runtimePlatformUser;

    /** @var bool */
    private $packageLoaded = false;

    /** @var array Кэш результатов проверки прав в рамках запроса. */
    private $permissionCache = [];

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
        $this->loadPackage();
    }

    /**
     * @return modX
     */
    public function getModx()
    {
        return $this->modx;
    }

    /**
     * {@inheritdoc}
     */
    public function getOption($key, $default = null)
    {
        return $this->modx->getOption($key, null, $default);
    }

    /**
     * {@inheritdoc}
     */
    public function now()
    {
        return time();
    }

    /**
     * {@inheritdoc}
     *
     * mxLogger — мягкая зависимость: если пакет установлен, операционные логи
     * уходят в него (там их удобно фильтровать по тэгу), иначе пишем в штатный
     * журнал ошибок MODX. В тройке логгер живёт в DI-контейнере, поэтому
     * проверяем и сервис, и исторический фасад $modx->mxl.
     */
    public function log($level, $message, array $context = [])
    {
        $logger = $this->findLogger();
        if ($logger) {
            try {
                // Порядок аргументов mxLogger: тэги, уровень, сообщение, контекст.
                // Сообщение уходит чистым: тэг и контекст у логгера — отдельные
                // поля грида, и дублировать их в тексте значит ломать фильтрацию,
                // ради которой логгер и подключён.
                $logger->log('mxapi', $level, $message, $context);

                return;
            } catch (\Throwable $exception) {
                // Ошибка типов — это \Error, а не \Exception, поэтому ловим
                // \Throwable: сигнатура соседнего пакета не наш контракт, он
                // может стоять любой версии. Сбой логгера уходит в штатный
                // журнал MODX и не рушит ответ клиенту.
                $message .= ' (mxLogger не принял запись: ' . $exception->getMessage() . ')';
            }
        }

        // Префикс и контекст строкой — только здесь: у журнала MODX полей для
        // тэга и структурированного контекста нет.
        $fallback = '[mxapi] ' . $message;
        if (!empty($context)) {
            $fallback .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $levels = [
            'debug' => modX::LOG_LEVEL_DEBUG,
            'info' => modX::LOG_LEVEL_INFO,
            'warning' => modX::LOG_LEVEL_WARN,
            'error' => modX::LOG_LEVEL_ERROR,
        ];
        $modxLevel = $levels[$level] ?? modX::LOG_LEVEL_ERROR;

        $this->modx->log($modxLevel, $fallback);
    }

    /**
     * {@inheritdoc}
     */
    public function findUserByUsername($username)
    {
        /** @var modUser|null $user */
        $user = $this->modx->getObject(modUser::class, ['username' => $username]);

        return $user ? $this->toPlatformUser($user) : null;
    }

    /**
     * {@inheritdoc}
     */
    public function findUserById($id)
    {
        /** @var modUser|null $user */
        $user = $this->modx->getObject(modUser::class, ['id' => (int)$id]);

        return $user ? $this->toPlatformUser($user) : null;
    }

    /**
     * {@inheritdoc}
     */
    public function verifyPassword(PlatformUser $user, $password)
    {
        $modxUser = $this->getModxUser($user->getId());

        return $modxUser ? (bool)$modxUser->passwordMatches($password) : false;
    }

    /**
     * {@inheritdoc}
     */
    public function getContextKey()
    {
        return is_object($this->modx->context) ? (string)$this->modx->context->get('key') : '';
    }

    /**
     * {@inheritdoc}
     *
     * ⚠️ modX::switchContext() → _initContext() при уже инициализированном MODX
     * выполняет `$this->user = null; $this->getUser();` (modX.php:2610 в MODX 3,
     * как и в двойке) — то есть сбрасывает подставленного нами пользователя и
     * берёт его из сессии. Поэтому после переключения пользователь
     * привязывается заново, иначе процессор побежал бы от анонима, причём молча.
     */
    public function useContext($key)
    {
        $key = trim((string)$key);
        if ($key === '') {
            return false;
        }

        if ($this->getContextKey() === $key) {
            return true;
        }

        if (!$this->modx->switchContext($key)) {
            $this->log('warning', 'Не удалось переключиться в контекст: ' . $key);

            return false;
        }

        $this->runtimeUser = null;
        $this->permissionCache = [];

        if ($this->runtimePlatformUser) {
            $this->setRuntimeUser($this->runtimePlatformUser);
        } else {
            $this->clearRuntimeUser();
        }

        return true;
    }

    /**
     * {@inheritdoc}
     *
     * Атрибуты доступа перезагружаются принудительно и под текущий контекст:
     * modUser кэширует их в сессии, а в API-режиме сессия анонимная и могла бы
     * отдать чужой или устаревший набор ACL.
     */
    public function setRuntimeUser(PlatformUser $user)
    {
        $modxUser = $this->getModxUser($user->getId());
        if (!$modxUser) {
            return;
        }

        $this->runtimeUser = $modxUser;
        $this->runtimePlatformUser = $user;
        $this->modx->user = $modxUser;
        $this->permissionCache = [];

        $this->ensureSession();
        $modxUser->getAttributes([], $this->getContextKey(), true);
    }

    /**
     * {@inheritdoc}
     *
     * Права проверяются политикой на namespace mxapi. Для non-sudo поведение
     * fail-closed: нет namespace, нет seed прав или нет ACL-записи для групп —
     * доступа нет. Иначе установка без настроенных доступов молча открывала бы
     * API всем менеджерам.
     */
    public function checkPermission(PlatformUser $user, $permission)
    {
        $cacheKey = $user->getId() . '|' . $permission;
        if (isset($this->permissionCache[$cacheKey])) {
            return $this->permissionCache[$cacheKey];
        }

        $result = $this->doCheckPermission($user, $permission);
        $this->permissionCache[$cacheKey] = $result;

        return $result;
    }

    /**
     * {@inheritdoc}
     *
     * ⚠️ В MODX 3 процессор адресуется полным именем класса
     * (\MODX\Revolution\Processors\...::class) — короткое имя из двойки отвечает
     * «Requested processor not found». Провайдеры эндпоинтов передают в
     * метаданных именно FQCN.
     */
    public function runProcessor($processor, array $properties = [], array $options = [])
    {
        $response = $this->modx->runProcessor($processor, $properties, $options);

        if (!$response instanceof ProcessorResponse) {
            // runProcessor возвращает null/'' , если процессор не найден.
            return new ProcessorResult(false, [], 'Процессор не найден или вернул некорректный ответ.');
        }

        $payload = $response->getResponse();
        if (is_string($payload)) {
            // modX::fromJSON() в тройке нет — декодируем сами.
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : ['response' => $payload];
        }
        if (!is_array($payload)) {
            $payload = ['response' => $payload];
        }

        // ⚠️ ProcessorResponse::isError() проверяет ключ success ТОЛЬКО когда
        // тело — массив (ProcessorResponse.php:105). Списочные процессоры
        // (getlist) отдают JSON-строку, и на ней isError() всегда возвращает
        // false — ошибка процессора прошла бы как успех. Поэтому судим по
        // декодированному success, и лишь если его нет — полагаемся на isError().
        if (array_key_exists('success', $payload)) {
            $success = (bool)$payload['success'];
        } else {
            $success = !$response->isError();
        }

        $message = isset($payload['message']) ? (string)$payload['message'] : '';
        if (!$success && $message === '') {
            $message = 'Ошибка процессора.';
        }

        $errors = [];
        if (isset($payload['errors']) && is_array($payload['errors'])) {
            $errors = $payload['errors'];
        }

        return new ProcessorResult($success, $payload, $message, $errors);
    }

    /**
     * {@inheritdoc}
     */
    public function invokeEvent($event, array $params = [])
    {
        $result = $this->modx->invokeEvent($event, $params);

        return is_array($result) ? $result : [];
    }

    /**
     * {@inheritdoc}
     */
    public function cacheGet($key, array $options = [])
    {
        $options = array_merge([xPDO::OPT_CACHE_KEY => 'mxapi'], $options);
        $value = $this->modx->getCacheManager()->get($key, $options);

        return $value === false ? null : $value;
    }

    /**
     * {@inheritdoc}
     */
    public function cacheSet($key, $value, $lifetime = 0, array $options = [])
    {
        $options = array_merge([xPDO::OPT_CACHE_KEY => 'mxapi'], $options);

        return (bool)$this->modx->getCacheManager()->set($key, $value, (int)$lifetime, $options);
    }

    /**
     * {@inheritdoc}
     */
    public function getTokenRepository()
    {
        if ($this->tokenRepository === null) {
            $this->tokenRepository = new Modx3TokenRepository($this->modx);
        }

        return $this->tokenRepository;
    }

    /**
     * {@inheritdoc}
     */
    public function getClientRepository()
    {
        if ($this->clientRepository === null) {
            $this->clientRepository = new Modx3ClientRepository($this->modx);
        }

        return $this->clientRepository;
    }

    /**
     * {@inheritdoc}
     */
    public function getLogRepository()
    {
        if ($this->logRepository === null) {
            $this->logRepository = new Modx3LogRepository($this->modx);
        }

        return $this->logRepository;
    }

    /**
     * @param PlatformUser $user
     * @param string $permission
     * @return bool
     */
    private function doCheckPermission(PlatformUser $user, $permission)
    {
        $modxUser = $this->getModxUser($user->getId());
        if (!$modxUser) {
            return false;
        }

        // ⚠️ modAccessibleObject::checkPolicy() выполняет проверку только при
        // SESSION_STATE_INITIALIZED, а иначе возвращает true
        // (modAccessibleObject.php:252 в MODX 3). То есть без сессии любая
        // проверка прав молча превращается в «разрешено». Fail-closed: нет
        // проверяемой сессии — нет доступа.
        if (!$this->ensureSession()) {
            $this->log('error', 'Состояние сессии не позволяет проверить права — доступ запрещён.', [
                'permission' => $permission,
                'context' => $this->getContextKey(),
            ]);

            return false;
        }

        /** @var modNamespace|null $namespace */
        $namespace = $this->modx->getObject(modNamespace::class, ['name' => 'mxapi']);
        if (!$namespace) {
            $this->log('error', 'Namespace mxapi не найден — проверка прав невозможна.');

            return false;
        }

        if ($modxUser->get('sudo')) {
            return (bool)$namespace->checkPolicy($permission, null, $modxUser);
        }

        if (!$this->permissionIsSeeded($permission)) {
            $this->log('warning', 'Право не заведено в политике: ' . $permission);

            return false;
        }

        if (!$this->namespaceHasAcl()) {
            $this->log('warning', 'Для namespace mxapi не выдан доступ ни одной группе.');

            return false;
        }

        return (bool)$namespace->checkPolicy($permission, null, $modxUser);
    }

    /**
     * Приводит сессию в состояние, при котором проверка прав вообще работает.
     *
     * modX::startSession() поднимает SESSION_STATE_INITIALIZED, если сессия ещё
     * не начиналась. В веб-запросе MODX обычно стартует её сам (при
     * anonymous_sessions), но полагаться на настройку, которую администратор
     * может выключить, нельзя. В CLI (XPDO_CLI_MODE) и после отправки заголовков
     * состояние принципиально недоступно — там проверка прав невозможна, и это
     * честнее сообщить, чем пропустить запрос.
     *
     * @return bool
     */
    private function ensureSession()
    {
        if ($this->modx->getSessionState() === modX::SESSION_STATE_INITIALIZED) {
            return true;
        }

        $this->modx->startSession();

        return $this->modx->getSessionState() === modX::SESSION_STATE_INITIALIZED;
    }

    /**
     * @param string $permission
     * @return bool
     */
    private function permissionIsSeeded($permission)
    {
        return $this->modx->getCount(modAccessPermission::class, ['name' => $permission]) > 0;
    }

    /**
     * @return bool
     */
    private function namespaceHasAcl()
    {
        return $this->modx->getCount(modAccessNamespace::class, [
            'target' => 'mxapi',
            'principal_class' => modUserGroup::class,
        ]) > 0;
    }

    /**
     * @param modUser $user
     * @return PlatformUser
     */
    private function toPlatformUser(modUser $user)
    {
        $blocked = false;
        /** @var modUserProfile|null $profile */
        $profile = $user->getOne('Profile');
        if ($profile) {
            $now = time();
            $blockedUntil = (int)$profile->get('blockeduntil');
            $blockedAfter = (int)$profile->get('blockedafter');
            $blocked = (bool)$profile->get('blocked')
                || $blockedUntil > $now
                || ($blockedAfter > 0 && $blockedAfter < $now);
        }

        return new PlatformUser(
            $user->get('id'),
            $user->get('username'),
            (bool)$user->get('sudo'),
            (bool)$user->get('active'),
            $blocked
        );
    }

    /**
     * @param int $id
     * @return modUser|null
     */
    private function getModxUser($id)
    {
        if ($this->runtimeUser && (int)$this->runtimeUser->get('id') === (int)$id) {
            return $this->runtimeUser;
        }

        /** @var modUser|null $user */
        $user = $this->modx->getObject(modUser::class, ['id' => (int)$id]);

        return $user ?: null;
    }

    /**
     * {@inheritdoc}
     */
    public function getGuardStore()
    {
        if ($this->guardStore === null) {
            $this->guardStore = new SqlGuardStore(
                $this->modx,
                (string)$this->modx->getOption('table_prefix', null, ''),
                function ($message) {
                    $this->log('error', $message);
                }
            );
        }

        return $this->guardStore;
    }

    /**
     * {@inheritdoc}
     */
    public function clearRuntimeUser()
    {
        $anonymous = $this->modx->newObject(modUser::class);
        $anonymous->fromArray(['id' => 0, 'username' => '(anonymous)'], '', true);
        $this->runtimeUser = null;
        $this->runtimePlatformUser = null;
        $this->permissionCache = [];
        $this->modx->user = $anonymous;
    }

    /**
     * {@inheritdoc}
     *
     * Повторяет штатный вход MODX (security/login): тот же счётчик в профиле и
     * те же настройки, поэтому блокировка общая с админкой.
     */
    public function registerLoginFailure(PlatformUser $user)
    {
        $profile = $this->getProfile($user);
        if (!$profile) {
            return;
        }

        $expired = (int)$profile->get('blockeduntil') > 0 && (int)$profile->get('blockeduntil') < time();
        $failures = $expired ? 1 : (int)$profile->get('failedlogincount') + 1;
        $profile->set('failedlogincount', $failures);

        $limit = (int)$this->modx->getOption('failed_login_attempts', null, 5);
        if ($limit > 0 && $failures >= $limit) {
            $minutes = (int)$this->modx->getOption('blocked_minutes', null, 60);
            $profile->set('blockeduntil', time() + 60 * max(1, $minutes));
        }
        $profile->save();
    }

    /**
     * {@inheritdoc}
     */
    public function registerLoginSuccess(PlatformUser $user)
    {
        $profile = $this->getProfile($user);
        if ($profile && (int)$profile->get('failedlogincount') > 0) {
            $profile->set('failedlogincount', 0);
            $profile->save();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getAuthStamp(PlatformUser $user)
    {
        $modxUser = $this->getModxUser($user->getId());

        return $modxUser
            ? hash('sha256', $user->getId() . '|' . $modxUser->get('password') . '|' . $modxUser->get('salt'))
            : '';
    }

    /**
     * @param PlatformUser $user
     * @return modUserProfile|null
     */
    private function getProfile(PlatformUser $user)
    {
        $modxUser = $this->getModxUser($user->getId());

        return $modxUser ? $modxUser->getOne('Profile') : null;
    }

    /**
     * Логгер mxLogger, если он есть на сайте.
     *
     * @return object|null
     */
    private function findLogger()
    {
        if (isset($this->modx->mxl) && is_object($this->modx->mxl) && method_exists($this->modx->mxl, 'log')) {
            return $this->modx->mxl;
        }

        try {
            if (isset($this->modx->services) && $this->modx->services->has('mxlogger')) {
                $logger = $this->modx->services->get('mxlogger');
                if (is_object($logger) && method_exists($logger, 'log')) {
                    return $logger;
                }
            }
        } catch (\Throwable $exception) {
            // Контейнер собирает сервис лениво: сбой чужого конструктора — не
            // повод ронять запрос, логи в этом случае уйдут в журнал MODX.
        }

        return null;
    }

    /**
     * Регистрация xPDO-пакета модели.
     *
     * Обычно это делает bootstrap.php пакета, который ядро подхватывает по
     * namespace. Повторный вызов безопасен и нужен там, где bootstrap не
     * отработал: консольные скрипты и ранняя инициализация.
     *
     * @return void
     */
    private function loadPackage()
    {
        if ($this->packageLoaded) {
            return;
        }

        $corePath = $this->modx->getOption(
            'mxapi.core_path',
            null,
            $this->modx->getOption('core_path') . 'components/mxapi/'
        );

        $this->modx->addPackage('MxApi\\Model', $corePath . 'src/', null, 'MxApi\\');
        $this->packageLoaded = true;
    }
}
