<?php

use App\Actions\Messaging\SendNotices;
use App\Jobs\ScanEvidenceJob;
use Symfony\Component\Yaml\Yaml;

/*
| The asynchronous contract (issue #404) stays sound: references resolve,
| every channel says whether it is built, live messages are the classes
| they name, every class that makes a message is listed as its sender,
| and no message carries an address, a device or a location.
*/

/**
 * @return array<string, mixed>
 */
function asyncApiSpec(): array
{
    /** @var array<string, mixed> $spec */
    $spec = Yaml::parseFile(dirname(__DIR__, 2).'/docs/02-design/api/asyncapi.yaml');

    return $spec;
}

/**
 * The node a local reference points to, or null when it does not resolve.
 *
 * @param  array<string, mixed>  $spec
 */
function asyncApiResolve(array $spec, string $ref): mixed
{
    if (! str_starts_with($ref, '#/')) {
        return null;
    }
    $node = $spec;
    foreach (explode('/', substr($ref, 2)) as $part) {
        $part = str_replace(['~1', '~0'], ['/', '~'], $part);
        if (! is_array($node) || ! array_key_exists($part, $node)) {
            return null;
        }
        $node = $node[$part];
    }

    return $node;
}

/**
 * Every value under a given key, anywhere in the document.
 *
 * @param  array<mixed>  $node
 * @return list<mixed>
 */
function asyncApiValues(array $node, string $key): array
{
    $found = [];
    foreach ($node as $k => $v) {
        if ($k === $key) {
            $found[] = $v;
        }
        if (is_array($v)) {
            array_push($found, ...asyncApiValues($v, $key));
        }
    }

    return $found;
}

/**
 * The message and payload schema for each message of a channel, followed
 * through their references.
 *
 * @param  array<string, mixed>  $spec
 * @param  array<string, mixed>  $channel
 * @return array<string, array{message: array<string, mixed>, payload: array<string, mixed>}>
 */
function asyncApiMessages(array $spec, array $channel): array
{
    $messages = [];
    foreach ($channel['messages'] ?? [] as $name => $entry) {
        /** @var array<string, mixed> $message */
        $message = isset($entry['$ref']) ? asyncApiResolve($spec, $entry['$ref']) : $entry;
        $payload = $message['payload'];
        /** @var array<string, mixed> $payload */
        $payload = isset($payload['$ref']) ? asyncApiResolve($spec, $payload['$ref']) : $payload;
        $messages[$name] = ['message' => $message, 'payload' => $payload];
    }

    return $messages;
}

/**
 * The classes under app/ whose source contains $needle.
 *
 * @return list<string>
 */
function asyncApiClassesContaining(string $needle): array
{
    $root = dirname(__DIR__, 2);
    $classes = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        /** @var SplFileInfo $file */
        $source = $file->getExtension() === 'php' ? file_get_contents($file->getPathname()) : false;
        if ($source === false || ! str_contains($source, $needle)) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($root.'/app/'), -strlen('.php'));
        $classes[] = 'App\\'.str_replace('/', '\\', $relative);
    }
    sort($classes);

    return $classes;
}

/**
 * The sorted senders an operation lists.
 *
 * @return list<string>
 */
function asyncApiSenders(string $operation): array
{
    /** @var list<string> $senders */
    $senders = asyncApiSpec()['operations'][$operation]['x-senders'];
    sort($senders);

    return $senders;
}

it('is AsyncAPI 3.1', function () {
    expect(asyncApiSpec()['asyncapi'])->toBe('3.1.0');
});

it('resolves every reference', function () {
    $spec = asyncApiSpec();
    foreach (array_unique(asyncApiValues($spec, '$ref')) as $ref) {
        expect(asyncApiResolve($spec, $ref))->not->toBeNull("{$ref} resolves");
    }
});

it('gives every channel a status and messages, and every operation a channel and messages of that channel', function () {
    $spec = asyncApiSpec();
    foreach ($spec['channels'] as $name => $channel) {
        expect($channel['x-status'] ?? null)->toBeIn(['planned', 'live'], $name)
            ->and($channel['address'] ?? null)->toBeString($name)
            ->and($channel['messages'] ?? [])->not->toBeEmpty($name);
    }
    foreach ($spec['operations'] as $name => $operation) {
        $channel = $operation['channel']['$ref'];
        expect($operation['action'])->toBeIn(['send', 'receive'], $name)
            ->and($channel)->toStartWith('#/channels/');
        foreach ($operation['messages'] as $message) {
            expect($message['$ref'])->toStartWith($channel.'/messages/');
        }
    }
});

it('makes each live message the class it names, with the constructor as its payload', function () {
    $spec = asyncApiSpec();
    $live = array_filter($spec['channels'], fn (array $channel): bool => $channel['x-status'] === 'live');
    expect($live)->not->toBeEmpty();
    foreach ($live as $name => $channel) {
        foreach (asyncApiMessages($spec, $channel) as ['message' => $message, 'payload' => $payload]) {
            $class = $message['x-class'] ?? null;
            expect(is_string($class) && class_exists($class))->toBeTrue("{$name}: the message names a class that exists");

            /** @var class-string $class */
            $constructor = (new ReflectionClass($class))->getConstructor();
            $parameters = array_map(fn (ReflectionParameter $p): string => $p->getName(), $constructor?->getParameters() ?? []);
            expect(array_keys($payload['properties']))->toBe($parameters, $class)
                ->and($payload['required'])->toBe($parameters, $class)
                ->and($payload['additionalProperties'])->toBeFalse();
        }
    }
});

it('names the queue the scan job uses, and every class that queues it', function () {
    $spec = asyncApiSpec();
    $jobs = asyncApiClassesContaining('use Illuminate\\Contracts\\Queue\\ShouldQueue;');

    expect($spec['channels']['evidenceScan']['address'])->toBe(ScanEvidenceJob::QUEUE)
        ->and($jobs)->toBe([ScanEvidenceJob::class])
        ->and(asyncApiSenders('queueScan'))->toBe(asyncApiClassesContaining('new ScanEvidenceJob('))
        ->and(class_exists($spec['operations']['scanEvidence']['x-handler']))->toBeTrue();
});

it('lists every class that builds a notice as a sender, and the channels the sender serves', function () {
    $spec = asyncApiSpec();

    expect(asyncApiSenders('sendNotice'))->toBe(asyncApiClassesContaining('new NoticeMessage('))
        ->and($spec['channels']['outsideNotice']['parameters']['channel']['enum'])->toBe(SendNotices::CHANNELS)
        ->and(interface_exists($spec['operations']['sendNotice']['x-port']))->toBeTrue();
});

it('sends nothing to the app by push but the word to sync', function () {
    $spec = asyncApiSpec();
    $payload = asyncApiMessages($spec, $spec['channels']['appSync'])['sync']['payload'];

    expect($payload['properties'])->toBe(['t' => ['const' => 'sync']])
        ->and($payload['additionalProperties'])->toBeFalse()
        ->and($spec['channels']['appSync']['x-status'])->toBe('planned');
});

it('has no field for an address, a user agent, a device or a location', function () {
    $spec = asyncApiSpec();
    $names = [];
    foreach (asyncApiValues($spec, 'properties') as $properties) {
        foreach (is_array($properties) ? array_keys($properties) : [] as $key) {
            $names[] = strtolower("{$key}");
        }
    }

    expect($names)->not->toBeEmpty()
        ->and(preg_grep('/(^|_)(ip|ips|ipaddress|ip_address|useragent|user_agent|deviceid|device_id|imei|latitude|longitude|lat|lng|geo|location)($|_)/', $names))->toBe([]);
});
