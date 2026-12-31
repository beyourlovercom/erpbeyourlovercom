<?php

namespace Tests\Feature;

use App\Modules\Identity\Application\VitaSupportOutbox;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class VitaLocalSentProjectionTest extends TestCase
{
    public function test_scoped_transport_accepts_only_actual_local_identity(): void
    {
        $id = str_repeat('a', 32);
        $box = str_repeat('b', 32);
        $path = '/v1/mailboxes/'.$box.'/outbox';
        $row = ['id' => $id, 'message_id' => '<'.$id.'@beyourlover.com>', 'original_source' => 'vita_local_sent', 'folder' => 'local_sent',
            'from' => 'vita@beyourlover.com', 'accepted_at' => 20000, 'sort_at' => 20000, 'unread' => false, 'subject' => 'Synthetic'];
        $service = new VitaSupportOutbox;
        $method = new ReflectionMethod($service, 'localSentRead');
        $query = ['query' => 'Synthetic', 'offset' => 0, 'limit' => 20];
        $calls = [];
        $send = function ($verb, $target, $data = []) use (&$calls, $row) {
            $calls[] = [$verb, $target, $data];

            return ['status' => 200, 'data' => str_ends_with($target, 'search') ? ['source' => 'vita_local_sent', 'items' => [$row], 'total' => 1, 'next' => null] : $row];
        };
        $this->assertSame(200, $method->invoke($service, $send, $path, $query)['status']);
        $this->assertSame([['POST', $path.'/local-sent/search', $query]], $calls);
        $this->assertSame(200, $method->invoke($service, $send, $path, ['job' => $id])['status']);
        $this->assertSame(['GET', $path.'/local-sent/'.$id, []], $calls[1]);
        $bad = fn () => ['status' => 200, 'data' => array_replace($row, ['uid' => 99])];
        $this->assertSame(503, $method->invoke($service, $bad, $path, ['job' => $id])['status']);
        $bad = fn () => ['status' => 200, 'data' => array_replace($row, ['folder' => 'sent'])];
        $this->assertSame(503, $method->invoke($service, $bad, $path, ['job' => $id])['status']);
        $this->assertSame(422, $method->invoke($service, $send, $path, ['job' => 'other'])['status']);
        $this->assertCount(2, $calls);
    }
}
