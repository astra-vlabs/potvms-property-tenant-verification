<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Core\Keccak;
use App\Services\Chain\ChainEncodingException;
use App\Services\Chain\RecordCanonicaliser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChainFixtures;

/**
 * RCS-1 canonical serialisation and the v1 record schemas (CHAIN-ARCHITECTURE.md §3, §4). A commitment
 * that PHP and JS cannot recompute byte for byte is worthless, so every fixture here is also run by
 * tests/js/canonical.test.mjs against public/assets/js/chain/canonical.js.
 */
final class RecordCanonicaliserTest extends TestCase
{
    private const BUILDERS = [
        'property' => 'forProperty',
        'tenancy' => 'forTenancy',
        'certificate' => 'forCertificate',
        'zrp_request' => 'forZrpRequest',
        'institution' => 'forInstitution',
        'audit_entry' => 'forAuditEntry',
    ];

    // ------------------------------------------------------------------ shared fixtures

    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function genericCases(): array
    {
        return ChainFixtures::cases('canonical/generic.json');
    }

    #[DataProvider('genericCases')]
    public function testGenericCaseIsByteExact(\stdClass $case): void
    {
        $this->assertSame($case->canonical, RecordCanonicaliser::canonicalise($case->input));
        $this->assertSame($case->keccak256, RecordCanonicaliser::hash($case->input));
    }

    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function recordCases(): array
    {
        return ChainFixtures::cases('canonical/records.json');
    }

    #[DataProvider('recordCases')]
    public function testNamedBuilderProducesTheExactRecord(\stdClass $case): void
    {
        $fields = ChainFixtures::input($case->fields);
        $method = self::BUILDERS[$case->type];
        $record = $case->type === 'audit_entry'
            ? RecordCanonicaliser::forAuditEntry($fields)
            : RecordCanonicaliser::$method($fields, $case->salt);

        $expected = ChainFixtures::toArray($case->record);
        ksort($expected);
        ksort($record);
        $this->assertSame($expected, $record);
        $this->assertSame($case->canonical, RecordCanonicaliser::canonicaliseRecord($record));
        $this->assertSame($case->keccak256, RecordCanonicaliser::hashRecord($record));
        $this->assertSame($record, $this->sorted(RecordCanonicaliser::build($case->type, $fields, $case->salt)));
    }

    #[DataProvider('recordCases')]
    public function testFixtureRecordValidatesAndHashesAsGiven(\stdClass $case): void
    {
        $record = ChainFixtures::toArray($case->record);
        $this->assertSame($record, RecordCanonicaliser::validate($record));
        $this->assertSame($case->canonical, RecordCanonicaliser::canonicaliseRecord($record));
        $this->assertSame($case->keccak256, RecordCanonicaliser::hashRecord($record));
        $this->assertSame($case->keccak256, '0x' . Keccak::hash($case->canonical));
    }

    /**
     * TC30 groundwork: a commitment binds every schema field and the salt, so editing any committed
     * column directly in MySQL (or swapping the stored salt) changes the hash the integrity checker
     * compares with the chain.
     */
    #[DataProvider('recordCases')]
    public function testEveryFieldAndTheSaltAreCommitted(\stdClass $case): void
    {
        $fields = ChainFixtures::input($case->fields);
        $record = RecordCanonicaliser::build($case->type, $fields, $case->salt);
        $commitment = RecordCanonicaliser::hashRecord($record);
        $candidates = ['3f0c2d9e-8a41-4b7e-9d15-6c2f0e7a1b34', '2027-01-01', '2027-01-01 00:00:00', '2027-01-01 00:00:00.000000', 'STAND 1 X', 'x'];

        foreach (RecordCanonicaliser::fields($case->type) as $name) {
            $current = $record[$name];
            $options = match (true) {
                is_bool($current) => [!$current],
                // A scope list, or (zrp_request v2, §18) the subjects a request covers.
                is_array($current) && array_is_list($current) => [
                    $current === ['current_residence'] ? ['identity_summary'] : ['current_residence'],
                    ['national_id:11111111A11'],
                ],
                default => array_values(array_filter($candidates, static fn (string $c): bool => $c !== $current)),
            };
            $edited = null;
            foreach ($options as $option) {
                try {
                    $edited = RecordCanonicaliser::build($case->type, array_replace($fields, [$name => $option]), $case->salt);
                    break;
                } catch (ChainEncodingException) {
                    continue;
                }
            }
            $this->assertNotNull($edited, 'found a valid edit for ' . $name);
            $this->assertNotSame($commitment, RecordCanonicaliser::hashRecord($edited), $name . ' is committed');
        }

        if ($case->salt !== null) {
            $resalted = RecordCanonicaliser::build($case->type, $fields, str_repeat('0', 64));
            $this->assertNotSame($commitment, RecordCanonicaliser::hashRecord($resalted), 'the salt is committed');
        }
    }

    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function rejectCases(): array
    {
        return ChainFixtures::cases('canonical/reject.json');
    }

    #[DataProvider('rejectCases')]
    public function testRejectedInput(\stdClass $case): void
    {
        if (($case->only ?? 'php') !== 'php') {
            $this->assertSame('js', $case->only);

            return;
        }
        try {
            if (isset($case->build)) {
                RecordCanonicaliser::build(
                    (string) $case->build->type,
                    ChainFixtures::input($case->build->fields),
                    $case->build->salt,
                );
            } elseif (isset($case->validate)) {
                RecordCanonicaliser::canonicaliseRecord(ChainFixtures::input($case->validate));
            } elseif (isset($case->input_json)) {
                RecordCanonicaliser::canonicalise(json_decode((string) $case->input_json, false, 512, JSON_THROW_ON_ERROR));
            } else {
                RecordCanonicaliser::canonicalise(ChainFixtures::untag($case->input));
            }
            $this->fail('Expected rejection: ' . $case->error);
        } catch (ChainEncodingException $e) {
            $this->assertSame($case->error, $e->reason, $e->getMessage());
        }
    }

    public function testFixturesHoldAtLeastFortyAcceptedCanonicalCases(): void
    {
        $accepted = count(ChainFixtures::load('canonical/generic.json')->cases)
            + count(ChainFixtures::load('canonical/records.json')->cases);
        $this->assertGreaterThanOrEqual(40, $accepted);

        $types = array_unique(array_map(static fn (\stdClass $c): string => $c->type, ChainFixtures::load('canonical/records.json')->cases));
        $this->assertSame($this->sortedList(RecordCanonicaliser::types()), $this->sortedList($types), 'every schema type has a fixture');
    }

    /**
     * Review finding 1: whether a stored audit value is committed as a string or as {"bytes": hex}
     * depends only on whether its bytes are well-formed UTF-8, and PHP (PCRE) and JS must agree on that
     * for every input (canonical/utf8.json, shared with tests/js/canonical.test.mjs).
     */
    public function testUtf8FixtureDecidesHowStoredAuditBytesAreCommitted(): void
    {
        $signedIn = ChainFixtures::cases('canonical/records.json')['audit_entry: signed-in action with a JSON context string as stored'][0];
        $base = ChainFixtures::input($signedIn->fields);
        $cases = ChainFixtures::load('canonical/utf8.json')->cases;
        $this->assertGreaterThanOrEqual(500, count($cases));
        foreach ($cases as $case) {
            $bytes = (string) hex2bin((string) $case->hex);
            $this->assertSame($case->valid, RecordCanonicaliser::isUtf8($bytes), $case->name);
            $record = RecordCanonicaliser::forAuditEntry(array_replace($base, ['user_agent' => $bytes]));
            $encoded = ['bytes' => $case->hex];
            if ($case->valid) {
                $this->assertSame($case->text, $bytes, $case->name);
                $this->assertSame($bytes, $record['user_agent'], $case->name);
                $withBytes = array_replace($record, ['user_agent' => $encoded]);
                $this->assertRejected('field_type', static fn () => RecordCanonicaliser::validate($withBytes));
            } else {
                $this->assertSame($encoded, $record['user_agent'], $case->name);
                $this->assertSame($record, RecordCanonicaliser::validate($record));
                $this->assertRejected('utf8', static fn () => RecordCanonicaliser::validate(array_replace($record, ['user_agent' => $bytes])));
            }
        }
    }

    /**
     * Review finding 1, end to end: the row an anonymous POST /login left (419, security.csrf_rejected,
     * a User-Agent with ED A0 80 stored verbatim by MariaDB) is now a committable leaf, and the record
     * survives json_encode, so it can be served to the browser and bridge as built.
     */
    public function testTheReviewedCsrfRowIsCommittable(): void
    {
        $row = [
            'id' => '0b8f7c1e-2d3a-4b5c-8d6e-7f8091a2b3c4', 'actor_user_id' => null, 'actor_institution_id' => null,
            'actor_role' => 'anonymous', 'action' => 'security.csrf_rejected', 'subject_type' => null, 'subject_id' => null,
            'outcome' => 'denied', 'purpose' => null, 'query_digest' => null, 'ip_address' => '127.0.0.1',
            'user_agent' => "Mozilla/5.0 \xED\xA0\x80 probe-8841", 'context' => null, 'created_at' => '2026-09-26 11:02:13.402117',
        ];
        $record = RecordCanonicaliser::forAuditEntry($row);
        $this->assertSame(['bytes' => bin2hex($row['user_agent'])], $record['user_agent']);
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', RecordCanonicaliser::hashRecord($record));
        $json = json_encode($record, JSON_THROW_ON_ERROR);
        $this->assertSame(RecordCanonicaliser::hashRecord($record), RecordCanonicaliser::hashRecord(json_decode($json, true)));
    }

    /**
     * Review finding 5: an associative json_decode is not a faithful generic RCS-1 input ({"0":…} becomes
     * a list, {} becomes []), but a canonical record survives it: every v1 field is a scalar, a list of
     * scope names or a {"bytes"} map. So chain_anchors.canonical_encrypted can be re-parsed either way.
     */
    #[DataProvider('recordCases')]
    public function testCanonicalRecordsRoundTripThroughJsonDecode(\stdClass $case): void
    {
        $associative = json_decode($case->canonical, true, 512, JSON_THROW_ON_ERROR);
        $objects = ChainFixtures::toArray(json_decode($case->canonical, false, 512, JSON_THROW_ON_ERROR));
        foreach ([$associative, $objects] as $record) {
            $this->assertSame($case->canonical, RecordCanonicaliser::canonicaliseRecord($record));
            $this->assertSame($case->keccak256, RecordCanonicaliser::hashRecord($record));
        }
    }

    public function testAssociativeJsonDecodeIsNotAFaithfulGenericInput(): void
    {
        $text = '{"x":{"0":"a","1":"b"},"y":{}}';
        $this->assertSame($text, RecordCanonicaliser::canonicalise(json_decode($text, false)));
        $this->assertSame('{"x":["a","b"],"y":[]}', RecordCanonicaliser::canonicalise(json_decode($text, true)));
    }

    /**
     * Review finding 7: at most 64 nested objects and arrays. Cycles (PHP references, a \stdClass that
     * contains itself) end there too instead of recursing without bound.
     */
    public function testNestingStopsAtTheDepthLimit(): void
    {
        $this->assertSame(64, RecordCanonicaliser::MAX_DEPTH);
        $cycle = ['x' => 1];
        $cycle['self'] = &$cycle;
        $this->assertRejected('depth', static fn () => RecordCanonicaliser::canonicalise($cycle));
        $object = new \stdClass();
        $object->self = $object;
        $this->assertRejected('depth', static fn () => RecordCanonicaliser::canonicalise($object));

        $deep = 'bottom';
        for ($i = 0; $i < 10000; $i++) {
            $deep = [$deep];
        }
        $this->assertRejected('depth', static fn () => RecordCanonicaliser::canonicalise(['a' => $deep]));
    }

    // ------------------------------------------------------------------ PHP-specific rules

    /**
     * An empty PHP array is ambiguous. Nested, it is a list ([]); a schema never has an object-typed
     * field, and a \stdClass is the way to say "empty object". The top level is always an object.
     */
    public function testEmptyPhpArrayIsAListUnlessItIsTheWholeRecord(): void
    {
        $this->assertSame('{}', RecordCanonicaliser::canonicalise([]));
        $this->assertSame('{"a":[]}', RecordCanonicaliser::canonicalise(['a' => []]));
        $this->assertSame('{"a":{}}', RecordCanonicaliser::canonicalise(['a' => new \stdClass()]));
        $this->assertSame('{}', RecordCanonicaliser::canonicalise(new \stdClass()));
    }

    public function testIntegerKeysOfAMapAreWrittenAsStrings(): void
    {
        $this->assertSame('{"10":2,"9":3,"b":1}', RecordCanonicaliser::canonicalise(['b' => 1, 10 => 2, 9 => 3]));
        $this->assertSame('{"x":{"1":"a"}}', RecordCanonicaliser::canonicalise(['x' => [1 => 'a']]));
    }

    public function testTopLevelListIsNotARecord(): void
    {
        $this->assertRejected('not_object', static fn () => RecordCanonicaliser::canonicalise(['a', 'b']));
        $this->assertRejected('not_object', static fn () => RecordCanonicaliser::canonicalise(42));
    }

    public function testObjectsOtherThanStdClassAreRejected(): void
    {
        $this->assertRejected('type', static fn () => RecordCanonicaliser::canonicalise(['d' => new \DateTimeImmutable('2026-09-26')]));
        $this->assertRejected('type', static fn () => RecordCanonicaliser::canonicalise(['f' => static fn () => 1]));
        $this->assertRejected('type', static fn () => RecordCanonicaliser::canonicalise(['o' => new \ArrayObject(['a' => 1])]));
        $this->assertRejected('not_object', static fn () => RecordCanonicaliser::canonicalise(new \ArrayObject(['a' => 1])));
    }

    public function testFloatsAreRejectedEvenWhenWhole(): void
    {
        $this->assertRejected('float', static fn () => RecordCanonicaliser::canonicalise(['x' => 1.0]));
        $this->assertRejected('float', static fn () => RecordCanonicaliser::canonicalise(['x' => -0.0]));
        $this->assertRejected('float', static fn () => RecordCanonicaliser::canonicalise(['x' => NAN]));
        $this->assertRejected('float', static fn () => RecordCanonicaliser::canonicalise(['x' => INF]));
        $this->assertRejected('int_range', static fn () => RecordCanonicaliser::canonicalise(['x' => 2.0 ** 53]));
    }

    public function testIntegerRangeIsTheJsSafeRange(): void
    {
        $this->assertSame('{"x":9007199254740991}', RecordCanonicaliser::canonicalise(['x' => 9007199254740991]));
        $this->assertSame('{"x":-9007199254740991}', RecordCanonicaliser::canonicalise(['x' => -9007199254740991]));
        $this->assertRejected('int_range', static fn () => RecordCanonicaliser::canonicalise(['x' => PHP_INT_MAX]));
        $this->assertRejected('int_range', static fn () => RecordCanonicaliser::canonicalise(['x' => PHP_INT_MIN]));
    }

    public function testInvalidUtf8InAKeyIsRejected(): void
    {
        $this->assertRejected('utf8', static fn () => RecordCanonicaliser::canonicalise(["\xC0\xAF" => 1]));
        $this->assertRejected('utf8', static fn () => RecordCanonicaliser::canonicalise(['ok' => ["\xED\xA0\x80" => 1]]));
    }

    /**
     * json_encode would escape "/" and U+2028/U+2029 and, without flags, every non-ASCII character.
     * RCS-1 (JCS) escapes none of them.
     */
    public function testStringsAreNotEscapedTheWayJsonEncodeDoes(): void
    {
        $value = "é/\u{2028}\u{2029}\u{1D413}\x7F";
        $this->assertSame('{"s":"' . $value . '"}', RecordCanonicaliser::canonicalise(['s' => $value]));
        $this->assertSame('{"s":"\u001f\u000b\b"}', RecordCanonicaliser::canonicalise(['s' => "\x1F\x0B\x08"]));
    }

    public function testHashIsKeccakOfTheCanonicalBytes(): void
    {
        $value = ['b' => [1, 'two', null], 'a' => 'Mùtasa'];
        $this->assertSame('0x' . Keccak::hash(RecordCanonicaliser::canonicalise($value)), RecordCanonicaliser::hash($value));
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', RecordCanonicaliser::hash($value));
    }

    public function testNewSaltIsThirtyTwoFreshRandomBytesInLowercaseHex(): void
    {
        $salt = RecordCanonicaliser::newSalt();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $salt);
        $this->assertNotSame($salt, RecordCanonicaliser::newSalt());
    }

    /**
     * The field lists are the §4 table. A change here is a new schema version, never an edit.
     */
    public function testSchemaFieldListsMatchTheArchitecture(): void
    {
        $this->assertSame(
            ['id', 'stand', 'address', 'city', 'locality', 'property_type', 'occupancy_type', 'managed_by'],
            RecordCanonicaliser::fields('property'),
        );
        $this->assertSame(
            ['id', 'reference', 'property_id', 'unit_id', 'tenant_profile_id', 'landlord_institution_id', 'start_date', 'end_date'],
            RecordCanonicaliser::fields('tenancy'),
        );
        $this->assertSame(
            ['id', 'reference', 'tenancy_id', 'tenant_profile_id', 'holder_name', 'certified_address', 'certified_city',
                'certified_unit_label', 'disclose_address', 'issued_at', 'expires_at'],
            RecordCanonicaliser::fields('certificate'),
        );
        // zrp_request is schema version 2 (§18): it commits the people the request covers.
        $this->assertSame(
            ['id', 'reference', 'officer_user_id', 'institution_id', 'docket_reference', 'lawful_purpose', 'requested_scope',
                'requested_expires_at', 'subjects'],
            RecordCanonicaliser::fields('zrp_request'),
        );
        $this->assertSame(2, RecordCanonicaliser::versionOf('zrp_request'));
        foreach (['property', 'tenancy', 'certificate', 'institution', 'audit_entry', 'account', 'audit_batch'] as $type) {
            $this->assertSame(1, RecordCanonicaliser::versionOf($type), $type);
        }
        $this->assertSame(['id', 'code', 'type', 'access_level'], RecordCanonicaliser::fields('institution'));
        $this->assertSame(
            ['id', 'actor_user_id', 'actor_institution_id', 'actor_role', 'action', 'subject_type', 'subject_id', 'outcome',
                'purpose', 'query_digest', 'ip_address', 'user_agent', 'context', 'created_at'],
            RecordCanonicaliser::fields('audit_entry'),
        );
        foreach (RecordCanonicaliser::types() as $type) {
            $this->assertSame($type !== 'audit_entry', RecordCanonicaliser::isSalted($type), $type);
        }
    }

    public function testRecordTypeMismatchWithBuilderIsImpossible(): void
    {
        $record = RecordCanonicaliser::forInstitution(
            ['id' => '0b8f7c1e-2d3a-4b5c-8d6e-7f8091a2b3c4', 'code' => 'CBZ', 'type' => 'bank', 'access_level' => 'confirmation'],
            str_repeat('ab', 32),
        );
        $this->assertSame('institution', $record['t']);
        $this->assertSame(1, $record['v']);
        $this->assertSame(str_repeat('ab', 32), $record['salt']);
    }

    // ------------------------------------------------------------------ helpers

    private function assertRejected(string $reason, callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected rejection: ' . $reason);
        } catch (ChainEncodingException $e) {
            $this->assertSame($reason, $e->reason, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function sorted(array $record): array
    {
        ksort($record);

        return $record;
    }

    /**
     * @param array<int, string> $list
     * @return list<string>
     */
    private function sortedList(array $list): array
    {
        sort($list);

        return array_values($list);
    }
}
