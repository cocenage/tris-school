# TRIS Academy 1.1 — обратная связь / Telegram

**Feature branch:** `feature/tris-1.1-feedback-unified` from integration HEAD `7cd090c4`.
**Status:** draft; no deployment. The following examples are illustrative, not production screenshots.

## Open in Academy (relative to the staging/local domain)

| Form | Employee | Administration |
|---|---|---|
| Inventory | `/applications/inventory` | `/admin/inventory-requests` |
| Day off | `/applications/weekend` | `/admin/day-off-requests` |
| Vacation | `/applications/vacation` | `/admin/vacation-requests` |
| Salary | `/applications/salary` | `/admin/salary-questions` |
| Schedule | `/applications/schedule` | `/admin/schedule-questions` |
| Feedback | `/applications/feedback` | `/admin/feedback-suggestions` |

Employee history: `/applications`. In Telegram, open the relevant existing supervisors' forum topic, then the button on the new card. Do not copy Mini App routes into a browser without the signed Telegram session. Admin backup review for a structured request: `/requests/structured/{kind}/{requestId}/admin` (admin only).

## Common layout

Every new compact card: TRIS ACADEMY → form title → employee → creation time (Europe/Rome) → contents → attachments if supported and present → decision → reviewer, decision time and delivery information. One button: “Рассмотреть заявку”, “Продолжить рассмотрение”, “Ответить” or “Открыть заявку” depending on the state. Numeric IDs are retained internally but omitted from new Telegram card titles.

### Examples (fictional data)

| Form | Initial contents, status = 🟡 Ожидает решения | Action and result on the same Telegram message |
|---|---|---|
| Inventory | Перчатки M — 3; Салфетки — 2 | Рассмотреть → 2 of 3 (reason: Осталось две пары), 2 of 2; 🟠 Частично одобрено; office pickup comment |
| Day off | 15.12.2026; 16.12.2026; Семейные обстоятельства | Рассмотреть → approve 15th, refuse 16th (reason: Недостаточно сотрудников); 🟠 Частично одобрено |
| Vacation | 21–23.12.2026, 3 dates; Поездка | Рассмотреть → Одобрить всё; ✅ Одобрено, all dates retained |
| Salary | Не учли две уборки; optional photo/PDF | Рассмотреть → Взять в работу → Решить вопрос, comment: Добавим к выплате; ✅ Одобрено |
| Schedule | Изменение графика; Перенести смену; optional file | Рассмотреть → Отказать; required reason: Нет замены; ❌ Отказано |
| Feedback | Предложение; Упростить поиск инструкций; optional video | Ответить → required text: Спасибо, рассмотрим предложение; ✅ Рассмотрено |

The existing compact screens provide item/date-level choices, reason fields for refusals and reduced quantities, preview before confirmation, and confirmation. Salary/schedule have an initial choice screen. Feedback is an answer, not a forced approval.

## End-to-end acceptance

1. On a test employee account, open the relevant form and submit. Confirm the request is stored in Academy, even when Telegram is unavailable. Use test forum destinations only.
2. Open the received Telegram message, check formatting, author, timestamps, attachment count and the button. In salary/schedule/feedback, JPEG/PNG, MP4 and other documents are separately queued as replies to the card; original files can be downloaded from the compact screen or Filament, subject to authorization. No images are taken from the web.
3. Click the button as a permitted manager. Choose the decision, fill required reasons, preview, confirm. Repeat without a reason and verify validation. Inspect a two-date request and partially approved inventory. Feedback only accepts a response.
4. Confirm the same group message ID is edited, not a second card. Open the employee's “Мои заявки” (/applications). Existing Android notification behavior is push-first (FCM accepted does not equal device receipt), with Telegram DM fallback.
5. Sign in as an administrator. Open the corresponding record in Filament. For dates/inventory use “Изменить решение”; for text forms change the status/comment and save. Verify version 2, prior decision history retained, new response and original card updated. Confirm an unauthorized user cannot correct a final decision.
6. Simulate a Telegram outage before source delivery. Decide from Academy first, then deliver the initial card once; the late card binds to the current decision. Repeat a stale decision and a delivery job, check no duplicate message or overwrite by an older structured decision.
7. For existing legacy requests, verify they remain functional; do not bulk-resend or migrate their old Telegram messages automatically.

## Testing on an isolated environment

Use the repository's existing development setup and test database. Set the six existing flags to true only in local/staging, with test chats and threads, not production:

```dotenv
STAFF_FORMS_DAY_OFF_TELEGRAM_REVIEW_ENABLED=true
STAFF_FORMS_VACATION_TELEGRAM_REVIEW_ENABLED=true
STAFF_FORMS_INVENTORY_TELEGRAM_REVIEW_ENABLED=true
STAFF_FORMS_SALARY_TELEGRAM_DECISIONS_ENABLED=true
STAFF_FORMS_SCHEDULE_TELEGRAM_DECISIONS_ENABLED=true
STAFF_FORMS_FEEDBACK_TELEGRAM_DECISIONS_ENABLED=true
```

```bash
php artisan migrate
php artisan optimize:clear
php artisan test tests/Unit/TelegramRequestCardTest.php tests/Feature/TelegramSalaryDecisionTest.php tests/Feature/TelegramStaffTextDecisionTest.php tests/Feature/TelegramStructuredDecisionTest.php tests/Feature/TelegramRequestSourceMessagesTest.php
php artisan queue:work --queue=default,telegram --tries=3
```

Use a dedicated staging bot and test identities for real Telegram testing. A local-only URL cannot be used as a Telegram Mini App unless it is exposed through a suitable HTTPS staging endpoint.

## Remaining acceptance gaps

- No live staging/device screenshots or test execution from the GitHub connector. CI and hands-on validation are required before merge.
- Legacy messages and records created without compact flags are not bulk converted. New unified styling is the compact workflow.
- Existing text-form originals remain on the existing public storage disk; the newly added download endpoint checks the request owner/authorized reviewer but is not a full storage privacy migration.
- Attachment support covers the three existing upload-enabled forms. Inventory/day-off/vacation employee forms do not acquire a new upload UI in this branch.
- New managed attachments support reconciliation and audited replacement/removal. Old cards without a managed manifest, ambiguous deliveries and Telegram refusal to delete require manual verification; originals are not deleted automatically.
- History is preserved in the existing decision models; the admin statistics page aggregates current outcomes and counts recorded versions. Historical backfill is not included.
- The migration makes Telegram source fields nullable; rollback must preserve decisions created without a source (no destructive down migration).
- The first card's delivery still uses existing reservation logic: uncertain API responses require reconciliation rather than blind resends.

## 13 декабря — управление вложениями и статистика

- Для новых карточек текстовых форм появился долговечный реестр синхронизации: при неполной постановке файлов в очередь планировщик восстанавливает недостающие отправки каждую минуту. Неопределённая отправка не повторяется; подтверждённый 429 и доказанный сбой до подключения допускают ограниченные повторные попытки.
- В Filament откройте запись зарплаты, графика или обратной связи → **Управление вложениями**. Отметьте старый файл, добавьте новый, укажите причину и сохраните. История содержит автора, причину, старый и новый состав. Сводка редактируется; старое сообщение с файлом удаляется только по подтверждённому ID. Если Telegram отказал, страница показывает «Требуется проверка»; кнопка повторной безопасной сверки не дублирует неоднозначные отправки.
- **Админка → Заявки → Статистика заявок**: /admin/request-statistics. Выберите период создания заявок. Общие показатели, шесть строк по типам, причины отказов/ограничений по датам, позициям и обращениям, записи версий, список проблемных синхронизаций. Старые статусы mapped без выдумывания отсутствующих причин. Решение считается один раз по текущему статусу; версии считаются отдельно.
- Применить новую миграцию на staging, включить шесть флагов только с тестовым ботом, проверить queue worker и scheduler. Исторические карты без реестра намеренно не редактируются, чтобы не удалять или повторно отправлять неизвестные сообщения.
- Ограничения: оригиналы остаются в текущем хранилище; Telegram может запрещать удаление старых сообщений. Вложения существуют в трёх исходных формах, не добавлены к остальным трём. Для неоднозначной отправки необходима ручная проверка в чате. Новые проверки требуют CI и ручной приёмки на staging.
