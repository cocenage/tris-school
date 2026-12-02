# TRIS staff knowledge foundation — 1.0

Staff knowledge continues to use Instruction and InstructionCategory.
KnowledgeEntity is a separate internal roadmap catalog. Existing IDs, slugs, favorites, blocks, primary category and publication flags remain unchanged.

## Record contract
- blocks JSON is the canonical ordered list of {type, data} objects. Schema version 1 is the existing Builder/Reader format: hero, text, warning, steps, checklist, faq, tips, image, video (external URL), links. Repeated image blocks already support a shared viewer.
- content_schema_version defaults to 1. Future incompatible formats need explicit migration and reader support.
- importance: normal, important, required. Classification only; is_featured remains pinning.
- source_metadata is nullable JSON. Initial Telegram shape: provider, chat_id (string), topic_id (string or null), message_ids (array of strings), optional imported_at ISO-8601 and export_format. Preserve multiple IDs for combined posts. No raw untrusted HTML or attachment binaries. Importer must deduplicate by source identifiers, not title; the migration alone does not enforce that.
- Existing draft/published/archived, is_public, is_emergency_safe and primary-category visibility remain authoritative. Additional categories are discovery links only, never permission grants.
- Additional categories are many-to-many; no copies of instructions. Avoid repeating the primary category as a secondary category.

## Deferred
Import review, source deduplication enforcement, local MP4 ingestion and protected delivery, gallery presentation, additional audience/access policy, acknowledgments, revision history, scheduling and links to quality controls. Existing public media storage is not a confidentiality boundary; sensitive content must not be imported there. Telegram HTML must be sanitized or converted to safe blocks before rendering. Do not automatically publish imported announcements.

## Verification
Apply the new migration only to the intended database. Then:
```powershell
php artisan test --compact tests/Feature/KnowledgeBasePagesTest.php tests/Feature/InstructionCategoryHierarchyTest.php
php artisan view:cache
```
Check old article URLs, listing in two categories, archived/draft/inactive-primary exclusions, favorites and editor save. Do not roll back after storing new metadata without exporting it first.
