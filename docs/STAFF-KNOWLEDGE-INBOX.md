# Knowledge inbox — first increment

Admin → База знаний → Неразобранные материалы → Загрузить экспорт Telegram.
Supports one Telegram Desktop HTML topic archive per ZIP, including paginated messages.html files.
Use the same permanent forum key for all topics of one forum, and a different key for other forums. IDs are deduplicated within that key. Conflicting edited source messages are counted, not overwritten.
Original ZIPs are retained privately on the local disk. No extraction of arbitrary paths, no automatic publication, no sending Telegram messages. Only ordinary messages are staged; original service messages remain in the ZIP.

Search/filter by topic, read the plain text and attachment inventory, select text-only messages and create a single unpublished non-public Instruction. Converted sources remain linked; skip/restore pending sources without deleting. Assign topics, tags and importance through the existing article editor. Drafts must be manually reviewed before publication.

Media-bearing messages remain pending; missing media is explicitly marked. The next increment must implement private attachment extraction, MIME validation, preview and authorized delivery to Reader, before conversion of media-bearing messages. No actual media is copied to public storage. Raw archives are retained and require backup/retention management; repeated uploads may leave additional private ZIPs. JSON import, source correction UI, split/merge published articles, and topic bulk management are deferred.

Requires PHP DOM and ZIP extensions, sufficient upload limits for up to 250 MiB and HTML limit 20 MiB, and the new migration. Laravel/Livewire/Pest and actual browser checks are required before rollout. Do not apply migration to production without approval.
