# TRIS Guide — обучение клинеров

## Сейчас: знакомство с Академией

- [x] Первый проход: пять кнопок нижней навигации, подсветка настоящих элементов.
- [x] Добровольное приглашение на Фокусе, возможность пропустить.
- [x] Повторное открытие: Профиль → Данные → Поддержка → Знакомство с Академией.
- [x] Учет просмотра через существующий UserFormGuide (без новой миграции).
- [ ] Приёмка на Android: узкий экран, все пять шагов, закрытие, повторное открытие, переходы Livewire, отдельные аккаунты клинеров, отсутствие приглашения для супервайзера.
- [ ] Следующий проход: Фокус/Планер, база знаний, поиск и квартиры, заявки, результаты контролей, Антикапля. Проверять актуальные UI и правила компании перед добавлением каждого урока.
- [ ] Справочные статьи в базе знаний; реальные скриншоты после визуальной приёмки.

## Дополнения к интерфейсу (до завершения Guide)

- Быстрые действия: реализованы долгое нажатие на Заявки и Контроли, ограничения по роли и отмена при движении. Приёмка на Android ещё нужна.
- Что нового: в профиле, на основе событий Академии и существующих отметок прочтения; публикация из DEV-панели, с необязательной ссылкой на раздел. Приёмка ещё нужна.

## Потом

- Личные итоги недели: персональная сводка выполненных задач и качества, с корректной ролью и без публичного сравнения сотрудников. Содержание и периодичность ещё согласовать.

## На оценку

- История движения заявки: пока не расширяем. Карточка уже показывает текущий статус, ответы, дату завершения/последнего ответа, решения по дням и позициям. Вернуться к отдельному таймлайну, если будет практическая необходимость.

Статусы реализации выше не означают завершённую приёмку. Первый Guide не отправляет реальные заявки, не меняет рабочие данные и не предназначен для обучения супервайзеров.

## Guide 3.0
- Twelve stable lesson ids, explicit manual entry, server-confirmed completion and cross-page resume.
- Actual read-only app routes, role-aware shortcuts, synthetic search example and native-widget availability check.
- Old completed onboarding tasks are not reopened; unfinished v2 guides start the new version from its first lesson.
- Android acceptance remains required: all roles, back/close/reopen, narrow viewport, native and browser builds, and no mutations outside guide progress.

## Release stories
- Six full-screen stories, manual task/profile entry, no required gestures or target-dependent advancement. Shared original SVG artwork; illustrative task and search content never mutates operational data.
- Existing twelve server IDs retained; boundaries 2/4/7/11/11/12; task completion only after confirmed final save. The widget and final story are replayed after interruption at progress 11.
- Interactive isolated DEV roles can open the same story; protected UI role preview remains excluded. Existing contextual first-visit hints and release article anchor remain separate.

## Live release tour (supersedes story mockups)
- The 12 existing lesson IDs now open actual Academy routes, with an unobtrusive native-layout card; no recreated screens, modal, required gesture, or target-dependent advancement.
- Real Vue Planner is expanded via its existing guide event; the actual authorized dock menu opens in demonstration mode without haptics or synthetic action clicks. Android launcher steps are explained, not simulated.
- Confirm each server acknowledgement before changing route, keep back/close available, and resume from confirmed progress. Already-completed guides replay without writes. Contextual hints remain independent.
