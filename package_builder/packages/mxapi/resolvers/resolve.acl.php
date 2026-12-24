<?php

/**
 * Resolver: права mxApi и политики доступа.
 *
 * Права эндпоинтов — шаблон mxapiTemplate, политика выдаётся на namespace mxapi.
 * Права админки — шаблон mxapiManagerTemplate, политика mxapiManager на контекст mgr.
 * Право load обязано быть и в шаблоне, и в политике namespace.
 *
 * @var \xPDO\Transport\xPDOTransport $transport
 * @var array $options
 */

use MODX\Revolution\modAccessContext;
use MODX\Revolution\modAccessPermission;
use MODX\Revolution\modAccessPolicy;
use MODX\Revolution\modAccessPolicyTemplate;
use MODX\Revolution\modAccessPolicyTemplateGroup;
use MODX\Revolution\modMenu;
use MODX\Revolution\modUserGroup;
use MODX\Revolution\modX;
use xPDO\Transport\xPDOTransport;

if ($transport->xpdo) {
    /** @var modX $modx */
    $modx = $transport->xpdo;

    // Права API-слоя. Пополнять при добавлении эндпоинта в ядро:
    // резолвер идемпотентный, на upgrade добавит только новые.
    $apiPermissions = [
        'load'              => 'Загрузка namespace mxapi (обязательно для любой проверки прав)',
        'mxapi_auth_token'  => 'Выпуск токенов mxApi',
        'mxapi_auth_revoke' => 'Отзыв токенов mxApi',
        'mxapi_meta_read'   => 'Чтение каталога эндпоинтов и OpenAPI',
    ];

    // Права слоя админки: проверяются в контексте mgr контроллером CMP и
    // mgr-процессорами.
    $mgrPermissions = [
        'mxapi_view'    => 'Просмотр CMP mxApi: каталог эндпоинтов и выгрузка OpenAPI',
        'mxapi_clients' => 'Управление клиентами mxApi: выпуск и отзыв ключей доступа',
    ];

    switch ($options[xPDOTransport::PACKAGE_ACTION]) {
        case xPDOTransport::ACTION_INSTALL:
        case xPDOTransport::ACTION_UPGRADE:
            /**
             * Заводит шаблон политики в нужной группе шаблонов или переводит в
             * неё существующий. Группа ищется по имени, а не по id: id штатных
             * групп на сайте не гарантирован.
             *
             * @return int id шаблона, 0 — не удалось создать
             */
            $ensureTemplate = function ($name, $groupName, $description, array $permissions) use ($modx) {
                /** @var modAccessPolicyTemplateGroup $group */
                $group = $modx->getObject(modAccessPolicyTemplateGroup::class, ['name' => $groupName]);
                if ($group) {
                    $groupId = (int)$group->get('id');
                } else {
                    // Нестандартный сайт: без группы шаблон не сохранить, а
                    // политика в группе Administrator хотя бы существует и выдаётся.
                    $groupId = 1;
                    $modx->log(modX::LOG_LEVEL_WARN, '[mxapi] Нет группы шаблонов ' . $groupName . ': шаблон ' . $name . ' остаётся в группе с id 1, в окне выдачи прав политика может быть не видна.');
                }

                /** @var modAccessPolicyTemplate $template */
                $template = $modx->getObject(modAccessPolicyTemplate::class, ['name' => $name]);
                if (!$template) {
                    $template = $modx->newObject(modAccessPolicyTemplate::class);
                    $template->fromArray([
                        'template_group' => $groupId,
                        'name' => $name,
                        'description' => $description,
                        'lexicon' => 'permissions',
                    ], '', true, true);
                    if (!$template->save()) {
                        $modx->log(modX::LOG_LEVEL_ERROR, '[mxapi] Не удалось создать шаблон политики ' . $name . '.');

                        return 0;
                    }
                    $modx->log(modX::LOG_LEVEL_INFO, '[mxapi] Создан шаблон политики ' . $name . '.');
                } elseif ((int)$template->get('template_group') !== $groupId) {
                    $template->set('template_group', $groupId);
                    $template->save();
                    $modx->log(modX::LOG_LEVEL_INFO, '[mxapi] Шаблон ' . $name . ' переведён в группу ' . $groupName . '.');
                }

                $templateId = (int)$template->get('id');

                foreach ($permissions as $permissionName => $permissionDescription) {
                    $exists = $modx->getObject(modAccessPermission::class, [
                        'template' => $templateId,
                        'name' => $permissionName,
                    ]);
                    if ($exists) {
                        continue;
                    }

                    /** @var modAccessPermission $permission */
                    $permission = $modx->newObject(modAccessPermission::class);
                    $permission->fromArray([
                        'template' => $templateId,
                        'name' => $permissionName,
                        'description' => $permissionDescription,
                        'value' => 1,
                    ], '', true, true);
                    $permission->save();
                    $modx->log(modX::LOG_LEVEL_INFO, '[mxapi] Добавлено право ' . $permissionName . ' в шаблон ' . $name . '.');
                }

                return $templateId;
            };

            // Имя mxapiTemplate не менять: в него дописывают права эндпоинтов
            // пакеты-провайдеры (msOrderTranslator ищет шаблон по имени).
            $apiTemplateId = $ensureTemplate(
                'mxapiTemplate',
                'Namespace',
                'Права эндпоинтов mxApi (политики выдаются на namespace mxapi)',
                $apiPermissions
            );
            $managerTemplateId = $ensureTemplate(
                'mxapiManagerTemplate',
                'Administrator',
                'Права админки mxApi (политики выдаются на контекст mgr)',
                $mgrPermissions
            );
            if (!$apiTemplateId || !$managerTemplateId) {
                return true;
            }

            // В 1.2.0–1.2.1 права админки жили в mxapiTemplate. Там они больше
            // ничего не дают, а в списке прав namespace-политики вводили бы в
            // заблуждение.
            foreach (array_keys($mgrPermissions) as $permissionName) {
                $stale = $modx->getObject(modAccessPermission::class, [
                    'template' => $apiTemplateId,
                    'name' => $permissionName,
                ]);
                if ($stale && $stale->remove()) {
                    $modx->log(modX::LOG_LEVEL_INFO, '[mxapi] Право ' . $permissionName . ' убрано из шаблона mxapiTemplate.');
                }
            }

            /**
             * Заводит политику или дописывает в неё недостающие права.
             *
             * На апгрейде существующая политика НЕ перезаписывается: то, что
             * администратор осознанно выключил, должно таким и остаться.
             * Меняется только шаблон, если политика стоит не на своём.
             */
            $ensurePolicy = function ($name, $description, $templateId, array $permissions) use ($modx) {
                $data = [];
                foreach (array_keys($permissions) as $permissionName) {
                    $data[$permissionName] = true;
                }

                /** @var modAccessPolicy $policy */
                $policy = $modx->getObject(modAccessPolicy::class, ['name' => $name]);
                if (!$policy) {
                    $policy = $modx->newObject(modAccessPolicy::class);
                    $policy->fromArray([
                        'name' => $name,
                        'description' => $description,
                        'parent' => 0,
                        'template' => $templateId,
                        'class' => '',
                        'lexicon' => 'permissions',
                    ], '', true, true);
                    $policy->set('data', $data);
                    if (!$policy->save()) {
                        $modx->log(modX::LOG_LEVEL_ERROR, '[mxapi] Не удалось создать политику ' . $name . '.');

                        return null;
                    }
                    $modx->log(modX::LOG_LEVEL_INFO, '[mxapi] Создана политика ' . $name . '.');

                    return $policy;
                }

                // ⚠️ Без json_decode: xPDO отдаёт data массивом.
                $current = $policy->get('data');
                if (!is_array($current)) {
                    $current = [];
                }
                $changed = false;
                foreach ($data as $permissionName => $value) {
                    if (!array_key_exists($permissionName, $current)) {
                        $current[$permissionName] = $value;
                        $changed = true;
                    }
                }
                if ($changed) {
                    $policy->set('data', $current);
                    $modx->log(modX::LOG_LEVEL_INFO, '[mxapi] Политика ' . $name . ' дополнена новыми правами.');
                }
                if ((int)$policy->get('template') !== (int)$templateId) {
                    $policy->set('template', $templateId);
                    $changed = true;
                    $modx->log(modX::LOG_LEVEL_INFO, '[mxapi] Политика ' . $name . ' переведена на свой шаблон.');
                }
                if ($changed) {
                    $policy->save();
                }

                return $policy;
            };

            $ensurePolicy(
                'mxapiDefault',
                'Полный доступ к встроенным эндпоинтам mxApi (выдаётся на namespace mxapi).',
                $apiTemplateId,
                $apiPermissions
            );

            $managerPolicy = $ensurePolicy(
                'mxapiManager',
                'Доступ к админке mxApi: каталог эндпоинтов и управление клиентами (выдаётся на контекст mgr).',
                $managerTemplateId,
                $mgrPermissions
            );

            // Назначение админской политики группе администраторов. Без него
            // пакет закрыл бы CMP от всех, включая тех, кто его ставил: права
            // mxapi_view и mxapi_clients объявлены в mxapiManagerTemplate, а
            // политика Administrator живёт на AdministratorTemplate — чужое
            // право туда не положить.
            // Работает потому, что modAccessibleObject::checkPolicy() перебирает
            // ВСЕ ACL-записи пользователя на цель и возвращает true на первом
            // совпадении: политики на один контекст складываются.
            //
            // Шаг выполняется ПОСЛЕ создания политик и на них не влияет: даже
            // если группы не окажется, политика уже в базе и её можно выдать
            // руками. Список групп не расширять именами конкретного сайта.
            if ($managerPolicy) {
                $policyId = (int)$managerPolicy->get('id');

                foreach (['Administrator'] as $groupName) {
                    /** @var modUserGroup $group */
                    $group = $modx->getObject(modUserGroup::class, ['name' => $groupName]);
                    if (!$group) {
                        // Штатной группы нет — сайт нестандартный; политика при
                        // этом создана, доступ выдаётся вручную.
                        continue;
                    }

                    $criteria = [
                        'principal_class' => modUserGroup::class,
                        'principal' => (int)$group->get('id'),
                        'target' => 'mgr',
                        'policy' => $policyId,
                    ];
                    if ($modx->getObject(modAccessContext::class, $criteria)) {
                        continue;
                    }

                    /** @var modAccessContext $access */
                    $access = $modx->newObject(modAccessContext::class);
                    $access->fromArray(array_merge($criteria, [
                        'authority' => 9999,
                    ]), '', true, true);
                    if ($access->save()) {
                        $modx->log(modX::LOG_LEVEL_INFO, '[mxapi] Политика mxapiManager назначена группе ' . $groupName . ' на контекст mgr.');
                    } else {
                        $modx->log(modX::LOG_LEVEL_ERROR, '[mxapi] Не удалось назначить mxapiManager группе ' . $groupName . '.');
                    }
                }
            }

            // Подстраховка пункта меню. Vehicle меню существующую запись modMenu
            // при апгрейде НЕ перезаписывает (доказано на mxLogger), поэтому
            // 'permissions' в transport.menu.php сам по себе доезжает только на
            // чистой установке.
            /** @var modMenu $menu */
            $menu = $modx->getObject(modMenu::class, ['namespace' => 'mxapi', 'action' => 'index']);
            if ($menu && (string)$menu->get('permissions') === '') {
                $menu->set('permissions', 'mxapi_view');
                $menu->save();
                $modx->log(modX::LOG_LEVEL_INFO, '[mxapi] Пункту меню mxapi проставлено право mxapi_view.');
            }

            $modx->getCacheManager()->refresh(['system_settings' => []]);
            break;

        case xPDOTransport::ACTION_UNINSTALL:
            // Политику и права не удаляем: с ними связаны выданные доступы групп,
            // а переустановка пакета не должна молча снимать доступ интеграциям.
            break;
    }
}

return true;
