<?php

use App\Services\Forms\StaffRequestStatistics;

it('maps legacy and compact statuses without treating text replies as approvals', function (): void {
    expect(StaffRequestStatistics::bucket('approved'))->toBe('approved')
        ->and(StaffRequestStatistics::bucket('issued'))->toBe('approved')
        ->and(StaffRequestStatistics::bucket('partially_issued'))->toBe('partial')
        ->and(StaffRequestStatistics::bucket('cancelled'))->toBe('rejected')
        ->and(StaffRequestStatistics::bucket('reviewed'))->toBe('reviewed')
        ->and(StaffRequestStatistics::bucket('closed'))->toBe('reviewed')
        ->and(StaffRequestStatistics::bucket('in_progress'))->toBe('open')
        ->and(StaffRequestStatistics::bucket('unknown'))->toBe('other');
});
