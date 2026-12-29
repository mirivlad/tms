[English](README.md) | [Русский](README.ru.md)

# TMS

TMS — лёгкая self-hosted система управления задачами для тех, кто хочет хранить задачи и данные на собственной инфраструктуре.

> **Текущий стабильный релиз:** `v0.8.0`

```text
ghcr.io/mirivlad/tms:v0.8.0
```

Тег `latest` указывает на последний стабильный релиз. Для воспроизводимой установки рекомендуется фиксировать конкретную версию. Проверенные CI сборки из `main` публикуются как `edge` и неизменяемые теги `sha-<commit>`.

## Что умеет TMS

- несколько изолированных пользователей;
- список задач, Kanban-доска и календарь;
- плотный адаптивный рабочий интерфейс для desktop, tablet и mobile;
- быстрое создание задач, форматированное описание, постоянные карточки задач со встроенными обсуждениями и вложения;
- статусы, типы задач, заказчики и типизированные пользовательские поля;
- личные и командные проекты с файлами, собственными статусами задач и пользовательскими полями;
- команды с ролями lead/member, приглашениями и назначением ответственных;
- обсуждения личных и командных проектов и задач с ответами, `@упоминаниями`, привязкой личной истории к владельцу и внутренним inbox уведомлений;
- расширенные фильтры, сортировка, пагинация и массовые операции;
- история изменений задач и проектов для важных действий;
- упорядоченные чек-листы задач с отображением прогресса;
- личные сохранённые представления списка задач с фильтрами, сортировкой и проектным контекстом;
- повторяющиеся задачи по календарю и через N дней после выполнения;
- язык, часовой пояс и тема отдельно для каждого пользователя;
- опциональная самостоятельная регистрация и подтверждение администратором;
- интеграция с ИИ по MCP со срочными и бессрочными токенами чтения и записи, с отдельным разрешением на удаление задач;
- уведомления по SMTP/email;
- Telegram через **Long polling** или **Webhook**, с HTTP/SOCKS-прокси и пользовательской проверкой доставки;
- восстановление пароля через браузер или локальную консоль;
- автоматические миграции MariaDB, Docker Compose и шаблон для Portainer;
- образы для `linux/amd64` и `linux/arm64`.

## Документация

| Раздел | Русский | English |
| --- | --- | --- |
| Установка, обновление, резервное копирование | [Установка](docs/INSTALLATION.ru.md) | [Installation](docs/INSTALLATION.md) |
| Администрирование | [Администрирование](docs/ADMINISTRATION.ru.md) | [Administration](docs/ADMINISTRATION.md) |
| Руководство пользователя | [Руководство пользователя](docs/USER_GUIDE.ru.md) | [User guide](docs/USER_GUIDE.md) |
| Полные User/Admin handbook'и (HTML/PDF в релизах) | [Сборка handbook'ов](docs/handbooks/README.md) | [Handbook build](docs/handbooks/README.md) |
| Контракт актуальности документации | [Политика](docs/DOCUMENTATION_POLICY.md) | [Policy](docs/DOCUMENTATION_POLICY.md) |
| Уведомления и Telegram | [Уведомления](docs/notifications.ru.md) | [Notifications](docs/notifications.md) |
| Вебхуки | [Вебхуки](docs/webhooks.ru.md) | [Webhooks](docs/webhooks.md) |
| FAQ | [FAQ](docs/FAQ.ru.md) | [FAQ](docs/FAQ.md) |
| Восстановление доступа | [Восстановление доступа](docs/ACCOUNT_RECOVERY.ru.md) | [Account recovery](docs/ACCOUNT_RECOVERY.md) |
| Архитектура | — | [Architecture](docs/ARCHITECTURE.md) |
| Границы проекта | — | [Project scope](docs/PROJECT_SCOPE.md) |
| Roadmap | — | [Roadmap](docs/ROADMAP.md) |
| История изменений | [История изменений](CHANGELOG.md) | [Changelog](CHANGELOG.md) |
| Политика безопасности | — | [Security](SECURITY.md) |

## Готовые учебники

Полные руководства текущего стабильного релиза можно открыть прямо из GitHub Release:

| Руководство | HTML | PDF |
| --- | --- | --- |
| Руководство пользователя — Русский | [Открыть HTML](https://github.com/mirivlad/tms/releases/download/v0.8.0/tms-user-handbook-ru.html) | [Скачать PDF](https://github.com/mirivlad/tms/releases/download/v0.8.0/tms-user-handbook-ru.pdf) |
| Руководство пользователя — English | [Open HTML](https://github.com/mirivlad/tms/releases/download/v0.8.0/tms-user-handbook-en.html) | [Download PDF](https://github.com/mirivlad/tms/releases/download/v0.8.0/tms-user-handbook-en.pdf) |
| Руководство администратора — Русский | [Открыть HTML](https://github.com/mirivlad/tms/releases/download/v0.8.0/tms-admin-handbook-ru.html) | [Скачать PDF](https://github.com/mirivlad/tms/releases/download/v0.8.0/tms-admin-handbook-ru.pdf) |
| Руководство администратора — English | [Open HTML](https://github.com/mirivlad/tms/releases/download/v0.8.0/tms-admin-handbook-en.html) | [Download PDF](https://github.com/mirivlad/tms/releases/download/v0.8.0/tms-admin-handbook-en.pdf) |

[Открыть релиз v0.8.0](https://github.com/mirivlad/tms/releases/tag/v0.8.0) с описанием изменений и всеми вложениями.

## Быстрый запуск готового образа

Скопируйте `.env.example` в `.env`, задайте как минимум `DB_PASS`, `APP_URL`, `APP_TIMEZONE`, `APP_LOCALE` и `SESSION_SECURE`, затем запустите:

```bash
docker compose -f compose.portainer.yaml up -d
```

Создайте первого администратора:

```bash
docker compose -f compose.portainer.yaml exec app php bin/create-admin.php admin admin@example.com
```

Откройте `APP_URL` и войдите. Настройка reverse proxy/TLS, Portainer, обновление, backup и полный список переменных описаны в [руководстве по установке](docs/INSTALLATION.ru.md).

## Основные принципы

- self-hosted в первую очередь;
- никакой логики тарифов, подписок и trial;
- никаких production-секретов и пользовательских данных в репозитории;
- данные пользователей изолированы по умолчанию;
- изменения схемы только через миграции;
- проверки безопасности находятся на повторно используемых границах, а не только в контроллерах;
- стабильные релизы публикуются только после CI.

## Локализация

Интерфейс поставляется на русском и английском языках. `APP_LOCALE=en|ru` задаёт язык установки по умолчанию. Авторизованный пользователь может переключить язык в интерфейсе; выбор в сессии имеет приоритет.

Начальные статусы и типы задач нового пользователя создаются на языке установки. Уже существующие пользовательские названия при переключении интерфейса автоматически не переименовываются.

## Разработка из исходников

```bash
cp .env.example .env
composer install
php bin/migrate.php
php bin/create-admin.php admin admin@example.com
composer check
php -S 127.0.0.1:8080 -t public
```

Эталонным окружением для интеграционных проверок остаётся Docker/Apache. `composer.lock` хранится в репозитории, поэтому CI и релизы используют одну базу зависимостей.

## Безопасность

TMS использует CSRF-защиту браузерных изменений, owner scope для приватных сущностей, параметризованные SQL-запросы, защищённое хранение вложений, безопасные session/remember-токены и шифрование секретов уведомлений. Release-blocking инварианты описаны в [SECURITY.md](SECURITY.md).

## Лицензия

TMS распространяется по GNU Affero General Public License версии 3 или, по вашему выбору, любой более поздней версии: `AGPL-3.0-or-later`.

Copyright (C) 2026 Vladimir Tomashevskiy.
[Аудит возможностей MCP и подключение клиентов](docs/MCP_CAPABILITIES.ru.md).

[Подключение через OAuth](docs/MCP_OAUTH.ru.md)
