<?php

declare(strict_types=1);

namespace Filevora\Tests\Unit;

use Filevora\Progress\Snapshot;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class ProgressSnapshotTest extends TestCase
{
    #[Group('cap:description-progress')]
    public function testDescriptionBlockOnlyExistsWhenARequestWasMade(): void
    {
        $this->assertNull(Snapshot::description([]));
        $this->assertNull(Snapshot::description(['describe_requested' => 0, 'description_status' => 'done']));
        $this->assertSame(['status' => 'pending', 'terminal' => false], Snapshot::description(['describe_requested' => 1, 'description_status' => 'pending']));
        $this->assertSame(['status' => 'pending', 'terminal' => false], Snapshot::description(['describe_requested' => 1, 'description_status' => null]));
        $this->assertSame(['status' => 'done', 'terminal' => true], Snapshot::description(['describe_requested' => 1, 'description_status' => 'done']));
        $this->assertSame(
            ['status' => 'failed', 'terminal' => true, 'errorCode' => 'DESCRIPTION_FAILED'],
            Snapshot::description(['describe_requested' => 1, 'description_status' => 'failed', 'description_error' => 'secret detail']),
        );
    }

    #[Group('cap:description-progress')]
    public function testStreamEndsWhenProcessingAndDescriptionAreBothFinal(): void
    {
        $pending = ['status' => 'pending', 'terminal' => false];

        $this->assertFalse(Snapshot::isFinal(['terminal' => false, 'state' => 'processing']));
        $this->assertTrue(Snapshot::isFinal(['terminal' => true, 'state' => 'ready']));
        $this->assertFalse(Snapshot::isFinal(['terminal' => true, 'state' => 'ready', 'description' => $pending]));
        $this->assertTrue(Snapshot::isFinal(['terminal' => true, 'state' => 'ready', 'description' => ['status' => 'done', 'terminal' => true]]));
        // No description job follows a failed, quarantined or deleted asset, so the stream does not wait.
        foreach (['failed', 'quarantined', 'deleted'] as $state) {
            $this->assertTrue(Snapshot::isFinal(['terminal' => true, 'state' => $state, 'description' => $pending]));
        }
    }
}
