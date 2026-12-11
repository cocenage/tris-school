<?php

use App\Models\Apartment;
use App\Models\ApartmentInformationAttachment;
use App\Models\ApartmentUserAccess;
use App\Models\User;
use App\Services\Apartments\ApartmentAccessService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    $schema = Schema::connection('sqlite');
    $schema->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('tris_id', 8)->nullable()->unique();
        $table->string('name')->nullable();
        $table->string('email')->nullable();
        $table->string('telegram_username')->nullable();
        $table->string('role')->default('cleaner');
        $table->string('status')->default('approved');
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });
    $schema->create('apartments', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('code')->nullable();
        $table->string('address')->nullable();
        $table->string('district', 40)->nullable();
        $table->string('image')->nullable();
        $table->text('notes')->nullable();
        $table->boolean('is_active')->default(true);
        $table->string('information_status')->default('published');
        $table->timestamp('information_updated_at')->nullable();
        $table->unsignedBigInteger('information_updated_by')->nullable();
        $table->timestamps();
    });
    $schema->create('control_responses', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('apartment_id')->nullable();
        $table->unsignedBigInteger('cleaner_id')->nullable();
        $table->unsignedBigInteger('supervisor_id')->nullable();
        $table->string('status')->nullable();
        $table->string('result_zone')->nullable();
        $table->date('inspection_date')->nullable();
        $table->date('cleaning_date')->nullable();
        $table->timestamp('sent_at')->nullable();
        $table->text('comment')->nullable();
        $table->timestamps();
    });
    $schema->create('coachings', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('apartment_id')->nullable();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->unsignedBigInteger('supervisor_id')->nullable();
        $table->date('inspection_date')->nullable();
        $table->text('reason')->nullable();
        $table->string('status')->nullable();
        $table->timestamps();
    });
    $schema->create('antigoccia_reports', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('apartment_id')->nullable();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('cleaner_name')->nullable();
        $table->date('cleaning_date')->nullable();
        $table->timestamps();
    });
    $schema->create('user_panel_accesses', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('panel');
        $table->boolean('can_access')->default(false);
        $table->timestamps();
    });
    $schema->create('apartment_user_access', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('apartment_id');
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('granted_by')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
        $table->unique(['apartment_id', 'user_id']);
    });
    foreach (['day_off_requests', 'vacation_requests', 'inventory_requests', 'salary_questions', 'schedule_questions', 'feedback_suggestions'] as $tableName) {
        $schema->create($tableName, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('answer_seen_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->text('admin_comment')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });
    }
    $schema->create('apartment_information_sections', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('apartment_id');
        $table->string('type', 40);
        $table->string('title');
        $table->text('content');
        $table->json('blocks')->nullable();
        $table->unsignedInteger('sort_order')->default(0);
        $table->boolean('is_visible')->default(true);
        $table->boolean('is_pinned')->default(false);
        $table->unsignedBigInteger('created_by')->nullable();
        $table->unsignedBigInteger('updated_by')->nullable();
        $table->timestamps();
    });
    $schema->create('apartment_information_attachments', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('apartment_id');
        $table->unsignedBigInteger('information_section_id')->nullable();
        $table->string('disk')->default('local');
        $table->string('path');
        $table->string('original_name');
        $table->string('mime_type');
        $table->unsignedBigInteger('file_size');
        $table->string('caption')->nullable();
        $table->unsignedInteger('sort_order')->default(0);
        $table->unsignedBigInteger('uploaded_by')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Storage::fake('local');
    DB::purge('sqlite');
});

function apartmentTestUser(string $role, string $name): User
{
    return User::create([
        'name' => $name,
        'email' => strtolower($role) . '-' . uniqid() . '@example.test',
        'role' => $role,
        'status' => 'approved',
        'is_active' => true,
    ]);
}

function apartmentTestRecord(string $name, string $status = 'published', bool $active = true): Apartment
{
    return Apartment::create(['name' => $name, 'address' => 'Test address', 'is_active' => $active, 'information_status' => $status]);
}

function grantApartmentAccess(Apartment $apartment, User $user, ?Carbon $expiresAt = null, ?User $grantedBy = null): ApartmentUserAccess
{
    return ApartmentUserAccess::create([
        'apartment_id' => $apartment->id,
        'user_id' => $user->id,
        'expires_at' => $expiresAt,
        'granted_by' => $grantedBy?->id,
    ]);
}

it('shows all apartments to admins and never derives staff access from old controls', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $cleaner = apartmentTestUser('cleaner', 'Cleaner');
    $supervisor = apartmentTestUser('supervisor', 'Supervisor');
    $first = apartmentTestRecord('First');
    $second = apartmentTestRecord('Second');
    $draft = apartmentTestRecord('Draft', 'draft');

    DB::table('control_responses')->insert([
        ['apartment_id' => $first->id, 'cleaner_id' => $cleaner->id, 'supervisor_id' => $supervisor->id],
        ['apartment_id' => $second->id, 'cleaner_id' => null, 'supervisor_id' => $supervisor->id],
    ]);

    $access = app(ApartmentAccessService::class);
    expect($access->visibleQuery($admin)->pluck('id')->all())->toHaveCount(3)
        ->and($access->visibleQuery($cleaner)->pluck('id')->all())->toBe([])
        ->and($access->visibleQuery($supervisor)->pluck('id')->all())->toBe([]);

    grantApartmentAccess($first, $cleaner, null, $admin);
    expect($access->visibleQuery($cleaner)->pluck('id')->all())->toBe([$first->id]);
});

it('allows only active explicit grants and blocks drafts for staff', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $cleaner = apartmentTestUser('cleaner', 'Cleaner');
    $published = apartmentTestRecord('Published');
    $draft = apartmentTestRecord('Draft', 'draft');
    grantApartmentAccess($published, $cleaner, null, $admin);
    grantApartmentAccess($draft, $cleaner, null, $admin);

    $this->actingAs($cleaner)->get(route('page-apartments'))->assertOk();
    $this->actingAs($cleaner)->get(route('page-apartments.show', $published))->assertOk();
    $this->actingAs($cleaner)->get(route('page-apartments.show', $draft))->assertForbidden();
    $this->actingAs($admin)->get(route('page-apartments.show', $draft))->assertOk();
});

it('supports indefinite and expiry-based access and revocation immediately', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $cleaner = apartmentTestUser('cleaner', 'Cleaner');
    $indefinite = apartmentTestRecord('Indefinite');
    $expired = apartmentTestRecord('Expired');
    grantApartmentAccess($indefinite, $cleaner, null, $admin);
    grantApartmentAccess($expired, $cleaner, now('Europe/Rome')->subDay(), $admin);
    $access = app(ApartmentAccessService::class);

    expect($access->canView($cleaner, $indefinite))->toBeTrue()
        ->and($access->canView($cleaner, $expired))->toBeFalse();

    $grant = $indefinite->accessGrants()->first();
    $access->revoke($admin, $grant);
    expect($access->canView($cleaner, $indefinite))->toBeFalse();
    $this->actingAs($cleaner)->get(route('page-apartments.show', $indefinite))->assertForbidden();
});

it('prevents non-managers from granting access and upserts duplicate grants', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $cleaner = apartmentTestUser('cleaner', 'Cleaner');
    $other = apartmentTestUser('cleaner', 'Other');
    $apartment = apartmentTestRecord('Apartment');
    $service = app(ApartmentAccessService::class);

    expect(fn () => $service->grant($cleaner, $apartment, $other))->toThrow(AuthorizationException::class);
    $first = $service->grant($admin, $apartment, $cleaner, now('Europe/Rome')->addDay());
    $second = $service->grant($admin, $apartment, $cleaner, now('Europe/Rome')->addDays(5));
    expect(ApartmentUserAccess::query()->count())->toBe(1)
        ->and($second->fresh()->expires_at->isFuture())->toBeTrue()
        ->and($first->id)->toBe($second->id);
});

it('supports bulk-style grants without duplicates', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $one = apartmentTestUser('cleaner', 'One');
    $two = apartmentTestUser('supervisor', 'Two');
    $apartment = apartmentTestRecord('Bulk apartment');
    $service = app(ApartmentAccessService::class);

    foreach ([$one, $two, $one] as $user) {
        $service->grant($admin, $apartment, $user);
    }

    expect(ApartmentUserAccess::query()->where('apartment_id', $apartment->id)->count())->toBe(2);
});

it('protects an apartment with active access from partial deletion', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $cleaner = apartmentTestUser('cleaner', 'Cleaner');
    $apartment = apartmentTestRecord('Protected apartment');
    grantApartmentAccess($apartment, $cleaner, null, $admin);

    expect(fn () => $apartment->delete())->toThrow(RuntimeException::class);
    expect(Apartment::query()->whereKey($apartment->id)->exists())->toBeTrue();
});

it('lets an administrator inspect drafts and records section authorship', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $draft = apartmentTestRecord('Draft apartment', 'draft');
    $this->actingAs($admin)->get(route('page-apartments.show', $draft))->assertOk();
    $section = $draft->informationSections()->create(['type' => 'access', 'title' => 'Доступ', 'content' => 'Тестовый текст', 'sort_order' => 1, 'is_visible' => true]);
    expect($section->created_by)->toBe($admin->id)
        ->and($section->updated_by)->toBe($admin->id)
        ->and($draft->fresh()->information_updated_by)->toBe($admin->id)
        ->and($draft->fresh()->information_updated_at)->not->toBeNull();
});

it('streams private attachments only through an authorized apartment route', function () {
    Storage::fake('local');
    $admin = apartmentTestUser('admin', 'Admin');
    $cleaner = apartmentTestUser('cleaner', 'Cleaner');
    $apartment = apartmentTestRecord('Attachment apartment');
    $other = apartmentTestRecord('Other apartment');
    grantApartmentAccess($apartment, $cleaner, null, $admin);
    Storage::disk('local')->put('apartment-information/test.pdf', 'safe test file');
    $attachment = ApartmentInformationAttachment::create(['apartment_id' => $apartment->id, 'disk' => 'local', 'path' => 'apartment-information/test.pdf', 'original_name' => 'test.pdf', 'mime_type' => 'application/pdf', 'file_size' => 14]);

    $this->actingAs($cleaner)->get(route('page-apartments.attachment', [$apartment, $attachment]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->actingAs($cleaner)->get(route('page-apartments.attachment', [$other, $attachment]))->assertNotFound();
});

it('rejects an attachment linked to a section from another apartment', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $first = apartmentTestRecord('First apartment');
    $second = apartmentTestRecord('Second apartment');
    $section = $first->informationSections()->create(['type' => 'general', 'title' => 'First section', 'content' => 'Content']);

    expect(fn () => ApartmentInformationAttachment::create([
        'apartment_id' => $second->id,
        'information_section_id' => $section->id,
        'disk' => 'local',
        'path' => 'apartment-information/invalid.pdf',
        'original_name' => 'invalid.pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 1,
        'uploaded_by' => $admin->id,
    ]))->toThrow(ValidationException::class);

    expect(ApartmentInformationAttachment::query()->count())->toBe(0);
});

it('escapes section content instead of rendering arbitrary html', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $apartment = apartmentTestRecord('Safe content apartment');
    $section = $apartment->informationSections()->create(['type' => 'general', 'title' => 'Описание', 'content' => '<script>alert(1)</script>']);
    $response = $this->actingAs($admin)->get(route('page-apartments.show', ['apartment' => $apartment, 'section' => $section->id]));
    $response->assertOk();
    expect($response->getContent())->not->toContain('<script>alert(1)</script>');
});


it('filters the apartment directory by explicitly assigned district without expanding grants', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $cleaner = apartmentTestUser('cleaner', 'Cleaner');
    $allowed = apartmentTestRecord('Allowed Navigli Home');
    $other = apartmentTestRecord('Allowed Lodi Home');
    $hidden = apartmentTestRecord('Hidden Navigli Home');
    $allowed->update(['district' => 'navigli']);
    $other->update(['district' => 'lodi']);
    $hidden->update(['district' => 'navigli']);
    grantApartmentAccess($allowed, $cleaner, null, $admin);
    grantApartmentAccess($other, $cleaner, null, $admin);

    \Livewire\Livewire::actingAs($cleaner)->test('apartments.page-apartments')
        ->set('tab', 'navigli')
        ->assertSee('Allowed Navigli Home')
        ->assertDontSee('Allowed Lodi Home')
        ->assertDontSee('Hidden Navigli Home');
});


it('creates one pending access request and applies an authorized decision without exposing apartment contents', function () {
    (require database_path('migrations/2026_11_30_010100_create_apartment_access_requests_table.php'))->up();
    config(['services.telegram.bot_token' => null, 'mobile_push.enabled' => false]);
    $admin = apartmentTestUser('admin', 'Access admin');
    $cleaner = apartmentTestUser('cleaner', 'Access cleaner');
    $apartment = apartmentTestRecord('Requestable home');
    $service = app(\App\Services\Apartments\ApartmentAccessRequests::class);
    $this->actingAs($cleaner);
    expect($service->catalog($cleaner)->whereKey($apartment->id)->exists())->toBeTrue()
        ->and(app(ApartmentAccessService::class)->canView($cleaner, $apartment))->toBeFalse();
    $request = $service->submit($cleaner, $apartment->id, 'Назначена уборка');
    expect($service->submit($cleaner, $apartment->id, 'Назначена уборка')->id)->toBe($request->id);
    $this->get(route('page-apartments.show', $apartment))->assertForbidden();
    expect(fn () => $service->decide($cleaner, $request->id, 'forever'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $this->actingAs($admin);
    expect($service->decide($admin, $request->id, 'week')->status)->toBe('approved')
        ->and(app(ApartmentAccessService::class)->canView($cleaner, $apartment))->toBeTrue()
        ->and($service->decide($admin, $request->id, 'reject')->status)->toBe('approved');
});


it('does not expose attachments of hidden apartment sections to staff with apartment access', function () {
    Storage::fake('local');
    $admin = apartmentTestUser('admin', 'Admin');
    $cleaner = apartmentTestUser('cleaner', 'Cleaner');
    $apartment = apartmentTestRecord('Hidden attachment apartment');
    grantApartmentAccess($apartment, $cleaner, null, $admin);
    $section = $apartment->informationSections()->create([
        'type' => 'access', 'title' => 'Hidden test section', 'content' => 'Hidden test content', 'is_visible' => false,
    ]);
    Storage::disk('local')->put('apartment-information/hidden.pdf', 'test');
    $attachment = $apartment->informationAttachments()->create([
        'information_section_id' => $section->id, 'disk' => 'local', 'path' => 'apartment-information/hidden.pdf',
        'original_name' => 'hidden.pdf', 'mime_type' => 'application/pdf', 'file_size' => 4,
    ]);
    $url = route('page-apartments.attachment', [$apartment, $attachment]);
    $this->actingAs($cleaner)->get($url)->assertForbidden();
    $this->get(route('page-apartments.show', $apartment))->assertOk()->assertDontSee('Hidden test section');
    $this->get(route('page-apartments.show', ['apartment' => $apartment, 'section' => $section->id]))->assertNotFound();
    $this->actingAs($admin)->get($url)->assertOk();
    $section->update(['is_visible' => true]);
    $this->actingAs($cleaner)->get($url)->assertOk();
});

it('separates active apartment grants from completed control participants and hides staff lists from cleaners', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $viewer = apartmentTestUser('cleaner', 'Viewer');
    $grantee = apartmentTestUser('cleaner', 'Granted test employee');
    $checked = apartmentTestUser('cleaner', 'Checked test employee');
    $draft = apartmentTestUser('cleaner', 'Draft test employee');
    $expired = apartmentTestUser('cleaner', 'Expired test employee');
    $apartment = apartmentTestRecord('Linked apartment');
    grantApartmentAccess($apartment, $viewer, null, $admin);
    grantApartmentAccess($apartment, $grantee, null, $admin);
    grantApartmentAccess($apartment, $expired, now()->subDay(), $admin);
    DB::table('control_responses')->insert([
        ['apartment_id' => $apartment->id, 'cleaner_id' => $checked->id, 'status' => 'sent'],
        ['apartment_id' => $apartment->id, 'cleaner_id' => $draft->id, 'status' => 'draft'],
    ]);
    $url = route('page-apartments.show', ['apartment' => $apartment, 'view' => 'journal']);
    $this->actingAs($admin)->get($url)->assertOk()
        ->assertSee('Granted test employee')->assertSee('Checked test employee')
        ->assertDontSee('Draft test employee')->assertDontSee('Expired test employee');
    $this->actingAs($viewer)->get($url)->assertOk()
        ->assertDontSee('Granted test employee')->assertDontSee('Checked test employee');
    expect(app(ApartmentAccessService::class)->canView($checked, $apartment))->toBeFalse();
});


it('opens passport sections separately and rejects section ids from other apartments', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $viewer = apartmentTestUser('cleaner', 'Viewer');
    $apartment = apartmentTestRecord('Passport home');
    $other = apartmentTestRecord('Other home');
    grantApartmentAccess($apartment, $viewer, null, $admin);
    $section = $apartment->informationSections()->create(['type' => 'cleaning', 'title' => 'Passport cleaning', 'content' => 'Detailed passport instruction']);
    $foreign = $other->informationSections()->create(['type' => 'access', 'title' => 'Foreign section', 'content' => 'Foreign content']);
    $this->actingAs($viewer)->get(route('page-apartments.show', $apartment))->assertOk()
        ->assertSee('Passport cleaning')->assertDontSee('Detailed passport instruction');
    $this->get(route('page-apartments.show', ['apartment' => $apartment, 'section' => $section->id]))->assertOk()
        ->assertSee('Detailed passport instruction');
    $this->get(route('page-apartments.show', ['apartment' => $apartment, 'section' => $foreign->id]))->assertNotFound();
});


it('shows only explicitly pinned visible sections in apartment quick access without duplicating them', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $cleaner = apartmentTestUser('cleaner', 'Cleaner');
    $apartment = apartmentTestRecord('Pin test home');
    grantApartmentAccess($apartment, $cleaner, null, $admin);
    $pinned = $apartment->informationSections()->create([
        'type' => 'wifi', 'title' => 'Pinned demo network', 'content' => 'Network instruction', 'is_pinned' => true,
    ]);
    $apartment->informationSections()->create([
        'type' => 'keys', 'title' => 'Unpinned demo keys', 'content' => 'Key instruction',
    ]);
    $apartment->informationSections()->create([
        'type' => 'custom', 'title' => 'Hidden pinned material', 'content' => 'Hidden instruction',
        'is_pinned' => true, 'is_visible' => false,
    ]);
    $url = route('page-apartments.show', $apartment);
    $response = $this->actingAs($cleaner)->get($url)->assertOk()
        ->assertSee('Быстрый доступ')->assertSeeInOrder(['Быстрый доступ', 'Pinned demo network', 'Документы и инструкции', 'Unpinned demo keys'])
        ->assertDontSee('Hidden pinned material');
    expect(substr_count($response->getContent(), 'Pinned demo network'))->toBe(1);

    $pinned->update(['is_pinned' => false]);
    $this->get($url)->assertOk()->assertDontSee('data-apartment-pinned', false)->assertSee('Pinned demo network');
});


it('renders structured apartment content while retaining legacy text and scoping galleries to the current section', function () {
    $admin = apartmentTestUser('admin', 'Admin');
    $cleaner = apartmentTestUser('cleaner', 'Cleaner');
    $apartment = apartmentTestRecord('Structured home');
    grantApartmentAccess($apartment, $cleaner, null, $admin);
    $section = $apartment->informationSections()->create([
        'type' => 'general', 'title' => 'Structured passport', 'content' => 'Legacy introduction',
        'blocks' => [
            ['type' => 'facts', 'data' => ['items' => [['label' => 'Area demo', 'value' => '62 m2']]]],
            ['type' => 'inventory', 'data' => ['items' => [['name' => 'Towels demo', 'quantity' => '4']]]],
            ['type' => 'checklist', 'data' => ['items' => [['text' => 'Check demo windows']]]],
            ['type' => 'gallery', 'data' => ['attachment_ids' => [999999]]],
            ['type' => 'warning', 'data' => ['title' => 'Warning demo', 'content' => '<script>alert(1)</script>']],
        ],
    ]);
    $this->actingAs($cleaner)->get(route('page-apartments.show', ['apartment' => $apartment, 'section' => $section->id]))
        ->assertOk()->assertSeeInOrder(['Legacy introduction','Area demo','62 m2','Towels demo','Check demo windows','Warning demo'])
        ->assertDontSee('<script>alert(1)</script>', false);
});


it('grants cleaning access only to assigned active approved cleaners on the scheduled Rome day', function () {
    $schema = Schema::connection('sqlite');
    $schema->create('tasks', function (Blueprint $table): void {
        $table->id();
        $table->string('type');
        $table->unsignedBigInteger('apartment_id')->nullable();
        $table->unsignedBigInteger('assigned_to')->nullable();
        $table->string('status');
        $table->timestamp('starts_at')->nullable();
        $table->timestamp('deadline_at')->nullable();
    });
    $schema->create('task_assignees', function (Blueprint $table): void {
        $table->unsignedBigInteger('task_id');
        $table->unsignedBigInteger('user_id');
    });

    $cleaner = apartmentTestUser('cleaner', 'Assigned cleaner');
    $second = apartmentTestUser('cleaner', 'Second assignee');
    $other = apartmentTestUser('cleaner', 'Other cleaner');
    $supervisor = apartmentTestUser('supervisor', 'Supervisor');
    $apartment = apartmentTestRecord('Cleaning home');
    $draft = apartmentTestRecord('Draft cleaning home', 'draft');
    $inactive = apartmentTestRecord('Inactive cleaning home', 'published', false);
    $permanent = apartmentTestRecord('Permanent home');
    grantApartmentAccess($permanent, $cleaner);

    $access = app(ApartmentAccessService::class);
    Carbon::setTestNow(Carbon::parse('2026-12-05 08:00:00', 'Europe/Rome'));
    try {
        $taskId = DB::table('tasks')->insertGetId([
            'type' => 'cleaning', 'apartment_id' => $apartment->id, 'assigned_to' => $cleaner->id,
            'status' => 'new', 'starts_at' => '2026-12-05 14:00:00', 'deadline_at' => '2026-12-05 16:00:00',
        ]);
        DB::table('task_assignees')->insert([
            ['task_id' => $taskId, 'user_id' => $second->id],
            ['task_id' => $taskId, 'user_id' => $supervisor->id],
        ]);
        foreach ([$draft, $inactive] as $unavailable) {
            DB::table('tasks')->insert([
                'type' => 'cleaning', 'apartment_id' => $unavailable->id, 'assigned_to' => $cleaner->id,
                'status' => 'new', 'deadline_at' => '2026-12-05 16:00:00',
            ]);
        }

        expect($access->canView($cleaner, $apartment))->toBeTrue()
            ->and($access->canView($second, $apartment))->toBeTrue()
            ->and($access->canView($other, $apartment))->toBeFalse()
            ->and($access->canView($supervisor, $apartment))->toBeFalse()
            ->and($access->canView($cleaner, $draft))->toBeFalse()
            ->and($access->canView($cleaner, $inactive))->toBeFalse();
        $this->actingAs($cleaner)->get(route('page-apartments.show', $apartment))->assertOk();

        DB::table('tasks')->where('id', $taskId)->update(['status' => 'done']);
        expect($access->canView($cleaner, $apartment))->toBeTrue();

        DB::table('tasks')->where('id', $taskId)->update(['status' => 'cancelled']);
        expect($access->canView($cleaner, $apartment))->toBeFalse()
            ->and($access->canView($second, $apartment))->toBeFalse();

        DB::table('tasks')->where('id', $taskId)->update(['status' => 'new', 'assigned_to' => $other->id]);
        expect($access->canView($cleaner, $apartment))->toBeFalse()
            ->and($access->canView($other, $apartment))->toBeTrue();

        DB::table('tasks')->where('id', $taskId)->update(['assigned_to' => $cleaner->id, 'type' => 'control']);
        expect($access->canView($cleaner, $apartment))->toBeFalse();
        DB::table('tasks')->where('id', $taskId)->update(['type' => 'cleaning', 'starts_at' => null]);
        expect($access->canView($cleaner, $apartment))->toBeTrue();

        Carbon::setTestNow(Carbon::parse('2026-12-06 00:00:00', 'Europe/Rome'));
        expect($access->canView($cleaner, $apartment))->toBeFalse()
            ->and($access->canView($second, $apartment))->toBeFalse()
            ->and($access->canView($cleaner, $permanent))->toBeTrue()
            ->and(ApartmentUserAccess::query()->where('apartment_id', $apartment->id)->exists())->toBeFalse();
        $this->actingAs($cleaner)->get(route('page-apartments.show', $apartment))->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});
