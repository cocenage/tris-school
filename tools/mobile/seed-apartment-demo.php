<?php

// Run only through: php artisan tinker --env=mobiledev --execute="require 'tools/mobile/seed-apartment-demo.php';"
use App\Models\Apartment;
use App\Models\ApartmentUserAccess;
use App\Models\AntigocciaApplication;
use App\Models\AntigocciaReport;
use App\Models\Coaching;
use App\Models\Control;
use App\Models\ControlResponse;
use App\Models\User;
use App\Services\Antigoccia\AntigocciaAssessment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

(function (): void {
    $expected = realpath(storage_path('app/mobile-dev/primary.sqlite'));
    $configured = config('database.connections.sqlite.database');
    if (! app()->environment('mobiledev') || config('app.url') !== 'http://127.0.0.1:8765'
        || config('database.default') !== 'sqlite' || ! $expected
        || ! is_string($configured) || realpath($configured) !== $expected
        || config('database.connections.sqlite.url')) {
        throw new RuntimeException('Refusing to seed outside isolated TRIS mobiledev SQLite.');
    }
    $actual = collect(DB::select('PRAGMA database_list'))->firstWhere('name', 'main');
    if (! $actual || realpath($actual->file) !== $expected) {
        throw new RuntimeException('Unexpected active database file.');
    }

    $admin = User::where('email', 'mobile-qa@example.invalid')->firstOrFail();
    if (! $admin->isApproved() || ! $admin->isAdmin()) {
        throw new RuntimeException('Expected approved QA administrator.');
    }

    $day = now('Europe/Rome')->startOfDay();
    $apartment = DB::transaction(function () use ($admin, $day) {
        $people = [];
        foreach ([
            'anna' => ['Анна · DEMO', 'cleaner'],
            'maria' => ['Мария · DEMO', 'cleaner'],
            'elena' => ['Елена · DEMO', 'cleaner'],
            'sofia' => ['София · DEMO', 'supervisor'],
        ] as $key => [$name, $role]) {
            $people[$key] = User::firstOrCreate(['email' => "apartment-demo-{$key}@example.invalid"], [
                'name' => $name, 'role' => $role, 'status' => 'approved',
                'is_active' => true, 'password' => Str::random(48), 'work_started_at' => $day->copy()->subMonths(5),
            ]);
        }

        $apartment = Apartment::updateOrCreate(['code' => 'TRIS-QA-APARTMENT-24'], [
            'name' => 'Milano 24 · DEMO',
            'address' => 'Учебный адрес — Milano (не реальный объект)',
            'district' => 'navigli',
            'is_active' => true, 'information_status' => 'published',
        ]);

        foreach ([$people['anna'], $people['maria'], $people['sofia']] as $employee) {
            ApartmentUserAccess::updateOrCreate(['apartment_id' => $apartment->id, 'user_id' => $employee->id], [
                'granted_by' => $admin->id, 'expires_at' => null,
            ]);
        }
        // Grant only the synthetic DEV preview identities, if already present.
        foreach (User::whereIn('email', ['mobile-preview-cleaner@example.invalid', 'mobile-preview-supervisor@example.invalid'])->get() as $preview) {
            ApartmentUserAccess::updateOrCreate(['apartment_id' => $apartment->id, 'user_id' => $preview->id], [
                'granted_by' => $admin->id, 'expires_at' => null,
            ]);
        }

        $sections = [
            ['general', 'Паспорт квартиры', "Демонстрационные сведения\nПлощадь: 62 м²\nКомнат: 2\nСпальных мест: 4\nСанузлов: 1\nЭтаж: 3\nЛифт: есть"],
            ['access', 'Как попасть в квартиру', "Тестовый объект, реального доступа нет.\nВ рабочей карточке здесь будет порядок входа в подъезд, этаж и инструкции по доступу."],
            ['keys', 'Ключи', "Комплект № 1 — рабочий.\nКомплект № 2 — резервный.\nПосле уборки вернуть комплект в назначенное место. Все сведения условные."],
            ['cleaning', 'Особенности уборки', "Кухня: проверить духовку, холодильник и фильтр вытяжки.\nВанная: протереть душевое стекло насухо, проверить слив.\nСпальня: осмотреть матрас и проверить комплектность постельного белья.\nПеред выходом: сделать обязательные фотографии."],
            ['laundry', 'Текстиль', "Двуспальные комплекты — 2\nОдноспальные комплекты — 2\nБольшие полотенца — 4\nМалые полотенца — 4\nКоврики для ванной — 1\nЗапас хранится в верхнем отделении шкафа."],
            ['supplies', 'Инвентарь и расходники', "Пылесос, швабра, ведро, салфетки микрофибра.\nМешки для мусора — 2 рулона.\nСредство для стекла — 1 флакон.\nПроверить остатки перед завершением уборки."],
            ['appliances', 'Техника и оборудование', "Стиральная машина — демонстрационная инструкция.\nКондиционер — пульт в гостиной.\nКофемашина — очистить поддон, проверить резервуар.\nПри обнаружении неисправности сообщить супервайзеру."],
            ['wifi', 'Wi-Fi', "Сеть: TRIS-DEMO\nПароль: DEMO-ONLY (условное значение, не действующий пароль)"],
            ['warnings', 'Важно', "Не использовать абразивные губки на стекле и нержавеющей стали.\nНе перемещать оборудование без согласования.\nНе оставлять влажный текстиль в шкафу."],
            ['waste', 'Мусор', "Демонстрационная инструкция.\nСортировать отходы и вынести перед завершением уборки. Место контейнеров в реальной квартире будет указано отдельно."],
            ['room', 'Гостиная', "Как должно выглядеть\nДиван собран, подушки на месте, стол свободен.\n\nЧто проверить\nПульт кондиционера, поверхность стола, пространство под диваном."],
            ['room', 'Спальня', "Как должно выглядеть\nКровать заправлена, чистое бельё, тумбочки свободны.\n\nЧто проверить\nМатрас, запасные комплекты, пространство под кроватью."],
            ['room', 'Кухня', "Как должно выглядеть\nЧистые столешницы, посуда убрана, раковина сухая.\n\nЧто проверить\nДуховка, холодильник, кофемашина, расходники."],
            ['room', 'Ванная', "Как должно выглядеть\nЧистое зеркало, сухое стекло душевой, сложенные полотенца.\n\nЧто проверить\nСлив, налёт на стекле, наличие мыла."],
            ['contacts', 'К кому обратиться', "По вопросам объекта — ответственный супервайзер.\nПо расходникам — заявка на инвентарь.\nПо неисправностям — сообщить руководителю."],
        ];

        foreach ($sections as $index => [$type, $title, $body]) {
            $apartment->informationSections()->updateOrCreate(['type' => $type, 'title' => $title], [
                'content' => $body, 'sort_order' => ($index + 1) * 10, 'is_visible' => true,
                'created_by' => $admin->id, 'updated_by' => $admin->id,
            ]);
        }

        // Real score calculation on a synthetic, inactive control template.
        $schema = [
            ['title' => 'Кухня', 'items' => [
                ['question' => 'Рабочая поверхность чистая?', 'answer_type' => 'options', 'answer_options_scored' => [
                    ['value' => 'yes', 'label' => 'Да', 'points' => 1], ['value' => 'no', 'label' => 'Нет', 'points' => 0],
                ]],
                ['question' => 'Посуда чистая?', 'answer_type' => 'options', 'answer_options_scored' => [
                    ['value' => 'yes', 'label' => 'Да', 'points' => 1], ['value' => 'no', 'label' => 'Нет', 'points' => 0],
                ]],
            ]],
            ['title' => 'Спальные места', 'items' => [
                ['question' => 'Постельное бельё чистое?', 'answer_type' => 'options', 'answer_options_scored' => [
                    ['value' => 'yes', 'label' => 'Да', 'points' => 2], ['value' => 'no', 'label' => 'Нет', 'points' => 0],
                ]],
                ['question' => 'Кровать заправлена?', 'answer_type' => 'options', 'answer_options_scored' => [
                    ['value' => 'yes', 'label' => 'Да', 'points' => 2], ['value' => 'no', 'label' => 'Нет', 'points' => 0],
                ]],
            ]],
        ];
        Model::withoutEvents(function () use ($admin, $apartment, $people, $schema, $day) {
            $control = Control::updateOrCreate(['slug' => 'tris-qa-apartment-24-control'], [
                'user_id' => $admin->id, 'name' => 'Контроль квартиры · DEMO', 'main' => $schema, 'is_active' => false,
            ]);
            $records = [];
            foreach ([['anna', 1, null], ['maria', 4, [0,0]], ['elena', 8, [1,0]], ['anna', 12, null], ['maria', 18, null]] as $i => [$who, $ago, $error]) {
                $answers = array_fill(0, 2, array_fill(0, 2, ['selected' => 'yes', 'custom' => '', 'media' => []]));
                if ($error !== null) {
                    $answers[$error[0]][$error[1]]['selected'] = 'no';
                }
                $date = $day->copy()->subDays($ago);
                $records[] = ControlResponse::updateOrCreate([
                    'apartment_id' => $apartment->id, 'control_id' => $control->id, 'comment' => "DEMO apartment control #".($i+1),
                ], [
                    'supervisor_id' => $people['sofia']->id, 'cleaner_id' => $people[$who]->id,
                    'cleaning_date' => $date, 'inspection_date' => $date, 'is_assigned' => true,
                    'schema_snapshot' => $schema, 'responses' => $answers, 'status' => 'sent', 'sent_at' => $date->copy()->setHour(15),
                    ...ControlResponse::calculateScores($schema, $answers),
                ]);
            }
            Coaching::updateOrCreate(['apartment_id' => $apartment->id, 'reason' => 'DEMO: Повторная отработка стандартов кухни.'], [
                'user_id' => $people['maria']->id, 'supervisor_id' => $people['sofia']->id, 'control_id' => $control->id,
                'control_response_ids' => (string) $records[1]->id,
                'cleaning_date' => $day->copy()->subDays(3), 'inspection_date' => $day->copy()->subDays(3),
                'status' => 'sent', 'sent_at' => $day->copy()->subDays(3)->setHour(13),
            ]);

            $applied = $day->copy()->subDays(21);
            // SQLite may store Eloquent date casts as YYYY-MM-DD 00:00:00.
            // Compare calendar dates rather than raw strings to avoid duplicate inserts.
            if (! AntigocciaApplication::query()->where('apartment_id', $apartment->id)
                ->whereDate('applied_on', $applied->toDateString())->exists()) {
                AntigocciaApplication::create([
                    'apartment_id' => $apartment->id, 'applied_on' => $applied,
                    'created_by' => $admin->id, 'notes' => 'DEMO: обработка поверхностей',
                ]);
            }
            foreach ([['anna', 14, 7], ['maria', 2, 19]] as $i => [$who, $ago, $days]) {
                $answers = array_fill_keys(array_keys(AntigocciaAssessment::SURFACES), ['dirt' => 1, 'removal' => 'easy', 'remaining' => 'no']);
                AntigocciaReport::updateOrCreate(['submission_uuid' => sprintf('e7a0d024-0000-4000-8000-%012d', $i+1)], [
                    'apartment_id' => $apartment->id, 'user_id' => $people[$who]->id, 'cleaner_name' => $people[$who]->name,
                    'cleaning_date' => $day->copy()->subDays($ago), 'days_since_previous_cleaning' => $days,
                    'answers' => $answers, 'photos' => [], 'remaining' => false,
                ]);
            }
        });

        $apartment->forceFill(['information_updated_at' => now(), 'information_updated_by' => $admin->id])->save();
        return $apartment;
    });

    // Optional synthetic image: no external URLs or actual property photographs.
    if (function_exists('imagecreatetruecolor')) {
        $img = imagecreatetruecolor(1000, 650);
        $bg = imagecolorallocate($img, 248, 246, 242);
        $ink = imagecolorallocate($img, 42, 31, 26);
        $room = imagecolorallocate($img, 226, 221, 213);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefill($img, 0, 0, $bg);
        imagestring($img, 5, 65, 40, 'MILANO 24 / DEMO FLOOR PLAN', $ink);
        foreach ([[65,100,495,360,'LIVING ROOM'],[505,100,935,360,'BEDROOM'],[65,370,350,590,'KITCHEN'],[360,370,640,590,'HALL'],[650,370,935,590,'BATHROOM']] as [$x1,$y1,$x2,$y2,$label]) {
            imagefilledrectangle($img,$x1,$y1,$x2,$y2,$room);
            imagerectangle($img,$x1,$y1,$x2,$y2,$ink);
            imagestring($img,5,$x1+20,$y1+20,$label,$ink);
        }
        imagefilledrectangle($img,100,185,235,320,$white);
        imagefilledrectangle($img,550,180,790,320,$white);
        imagefilledrectangle($img,100,450,295,475,$white);
        imagefilledrectangle($img,700,460,890,550,$white);
        ob_start(); imagepng($img); $bytes = ob_get_clean(); imagedestroy($img);
        $file = 'tris-mobile-demo/apartment-24-plan.png';
        if (! Storage::disk('public')->put($file, $bytes)) {
            throw new RuntimeException('Cannot write demo cover.');
        }
        $apartment->update(['image' => $file]);
        $section = $apartment->informationSections()->where('type', 'general')->firstOrFail();
        $private = 'tris-mobile-demo/apartment-24-plan.png';
        if (! Storage::disk('local')->put($private, $bytes)) {
            throw new RuntimeException('Cannot write demo attachment.');
        }
        $apartment->informationAttachments()->updateOrCreate(['disk' => 'local', 'path' => $private], [
            'information_section_id' => $section->id, 'original_name' => 'demo-plan.png',
            'mime_type' => 'image/png', 'file_size' => strlen($bytes), 'caption' => 'Условный план квартиры · DEMO',
            'sort_order' => 10, 'uploaded_by' => $admin->id,
        ]);

        // These are schematic crops of the demo floor plan, not actual room photographs.
        foreach ([
            ['Гостиная', 'living', 65, 100, 431, 261],
            ['Спальня', 'bedroom', 505, 100, 431, 261],
            ['Кухня', 'kitchen', 65, 370, 286, 221],
            ['Ванная', 'bathroom', 650, 370, 286, 221],
        ] as [$title, $key, $x, $y, $width, $height]) {
            $source = imagecreatefromstring($bytes);
            $crop = imagecrop($source, ['x' => $x, 'y' => $y, 'width' => $width, 'height' => $height]);
            imagedestroy($source);
            if ($crop === false) {
                continue;
            }
            ob_start();
            imagepng($crop);
            $roomBytes = ob_get_clean();
            imagedestroy($crop);
            $roomPath = "tris-mobile-demo/apartment-24-room-{$key}.png";
            if (!Storage::disk('local')->put($roomPath, $roomBytes)) {
                throw new RuntimeException('Cannot write demo room illustration.');
            }
            $roomSection = $apartment->informationSections()->where('type', 'room')->where('title', $title)->firstOrFail();
            $apartment->informationAttachments()->updateOrCreate(['disk' => 'local', 'path' => $roomPath], [
                'information_section_id' => $roomSection->id, 'original_name' => "demo-{$key}.png",
                'mime_type' => 'image/png', 'file_size' => strlen($roomBytes),
                'caption' => 'Условная схема помещения · DEMO',
                'sort_order' => 10, 'uploaded_by' => $admin->id,
            ]);
        }
    } else {
        echo "GD unavailable: demo image skipped.\n";
    }

    echo "Demo apartment ID: {$apartment->id}\n";
    echo "Open: ".route('page-apartments.show', $apartment)."\n";
    echo "Sections: ".$apartment->informationSections()->count()."\n";
    echo "Controls: ".$apartment->controlResponses()->count()."\n";
    echo "No notifications sent by demo check creation; no real addresses or access codes used.\n";
})();
