<?php

declare(strict_types=1);

namespace WicketGF;

// No direct access
defined('ABSPATH') || exit;

/**
 * Centralized MDP field discovery service.
 *
 * Consolidates field definitions for all MDP target objects:
 * - person_profile: static attributes from MDP PATCH schema
 * - org_profile: static attributes from MDP PATCH schema
 * - additional_info: dynamic discovery via GET /json_schemas API endpoint
 * - preferences: dynamic discovery via the MDP communication preferences registry
 *
 * All methods return arrays of ['value' => string, 'label' => string]
 * for direct consumption by GF dropdowns.
 */
class MdpFieldDiscovery
{
    /**
     * Transient key for caching json_schemas discovery results.
     *
     * Bumped to v6 in WWID-3020: rows gained `scope`, the resource types
     * the schema is bound to via json_schema_resources. A stale v5 cache
     * would keep unscoped rows serving every schema to both entity
     * dropdowns for 12h.
     *
     * v5: rows gained required_when and properties declared only inside
     * dependencies / root combinators join the target list (WWID-3024).
     *
     * v4: payload gained array-typed targets (WWID-2980).
     * v3: payload is ['properties' => rows, 'ids' => [slug => uuid]]
     * (see discoverSchemaFields()). Versioned so stale transients
     * are never read with the new shape.
     */
    private const CACHE_KEY_SCHEMAS = 'wicket_gf_mdp_schemas_v6';

    /**
     * Entity key to the MDP resource type a schema is bound to through
     * json_schema_resources (JsonSchemaResource::RESOURCE_TYPE_MAPPING).
     */
    private const ENTITY_RESOURCE_TYPES = ['person' => 'people', 'organization' => 'organizations'];

    /**
     * Transient key for caching org type choices.
     *
     * Payload: rows of ['value' => resource-type slug, 'label' => name_en].
     * Versioned like CACHE_KEY_SCHEMAS so stale shapes are never read; v2
     * skips non-organization rows, which v1 could have cached on dev stacks.
     */
    private const CACHE_KEY_ORG_TYPES = 'wicket_gf_mdp_org_types_v2';

    /**
     * Transient marking a recent org type discovery failure (short TTL).
     *
     * Separate from CACHE_KEY_API_FAIL on purpose: an org type outage (or a
     * fake/local MDP without the route) must not blank schema and preference
     * discovery, and vice versa.
     */
    private const CACHE_KEY_ORG_TYPES_FAIL = 'wicket_gf_mdp_org_types_fail';

    /**
     * Transient marking a recent discovery failure (short TTL).
     *
     * During an MDP API outage, this stops every form save from re-issuing
     * a synchronous API call, and lets consumers distinguish "API failed"
     * from "API answered, genuinely zero fields" before mutating anything.
     */
    private const CACHE_KEY_API_FAIL = 'wicket_gf_mdp_api_fail';

    /**
     * Short TTL for the failure marker (seconds).
     */
    private const CACHE_TTL_FAIL = 60;

    /**
     * Whether the most recent discovery attempt in this request failed.
     */
    private bool $discovery_failed = false;

    /**
     * Transient key for caching preferences discovery results.
     *
     * Bumped to v2 in WWID-3018: discovery moved from a person-sample to
     * the communication preferences registry, so the payload now carries
     * registry labels and sublist targets. A stale v1 transient would
     * keep hiding those targets for 12h and let the form-save sanitizer
     * strip newly mapped sublists.
     */
    private const CACHE_KEY_PREFS = 'wicket_gf_mdp_preferences_v2';

    /**
     * Default cache TTL in seconds (12 hours). Filterable.
     */
    private const CACHE_TTL_DEFAULT = 43200;

    /**
     * Get all target fields grouped by entity type, then target object.
     *
     * The form editor consumes the per-entity shape; contact lists differ
     * per entity only in default order, and additional-info lists are
     * scoped to the entity's schemas (WWID-3020).
     *
     * @return array<string, array<string, array<array{value: string, label: string}>>>
     */
    public function getAllTargetFields(): array
    {
        $objects = [
            'person_profile',
            'org_profile',
            'additional_info',
            'org_additional_info',
            'preferences',
            'addresses',
            'phones',
            'emails',
            'web_addresses',
        ];
        $result = [];
        foreach (['person', 'organization'] as $entity_type) {
            foreach ($objects as $object) {
                $result[$entity_type][$object] = $this->getTargetFields($object, $entity_type);
            }
        }

        return $result;
    }

    /**
     * Get target fields for a specific target object.
     *
     * @param string $target_object The target object key.
     * @param string $entity_type   'person' or 'organization'; '' gives entity-neutral lists. Contact lists reorder per entity; additional-info lists scope per entity.
     * @return array<array{value: string, label: string}>
     */
    public function getTargetFields(string $target_object, string $entity_type = ''): array
    {
        return match ($target_object) {
            'person_profile'      => $this->getPersonProfileFields(),
            'org_profile'         => $this->getOrgProfileFields(),
            'additional_info'     => $this->getAdditionalInfoFields($entity_type),
            'org_additional_info' => $this->getAdditionalInfoFields($entity_type),
            'preferences'         => $this->getPreferencesFields(),
            'addresses', 'phones', 'emails', 'web_addresses' => $this->getContactFields($target_object, $entity_type),
            default               => [],
        };
    }

    /**
     * Get valid field value strings for a specific target object.
     *
     * @param string $target_object The target object key.
     * @param string $entity_type   'person' or 'organization'; '' gives entity-neutral contact lists.
     * @return string[]
     */
    public function getTargetFieldValues(string $target_object, string $entity_type = ''): array
    {
        $fields = $this->getTargetFields($target_object, $entity_type);

        return array_map(
            static fn (array $f): string => $f['value'],
            $fields
        );
    }

    /**
     * Person profile fields (static, filterable).
     *
     * Top-level attributes on PATCH /people/{uuid}.
     *
     * @return array<array{value: string, label: string}>
     */
    public function getPersonProfileFields(): array
    {
        $fields = [
            ['value' => 'attributes.given_name',       'label' => __('First Name', 'wicket-gf')],
            ['value' => 'attributes.family_name',      'label' => __('Last Name', 'wicket-gf')],
            ['value' => 'attributes.additional_name',  'label' => __('Additional Name', 'wicket-gf')],
            ['value' => 'attributes.alternate_name',   'label' => __('Alternate Name', 'wicket-gf')],
            ['value' => 'attributes.full_name',        'label' => __('Full Name', 'wicket-gf')],
            ['value' => 'attributes.gender',           'label' => __('Gender', 'wicket-gf')],
            ['value' => 'attributes.honorific_prefix', 'label' => __('Honorific Prefix', 'wicket-gf')],
            ['value' => 'attributes.honorific_suffix', 'label' => __('Honorific Suffix', 'wicket-gf')],
            ['value' => 'attributes.preferred_pronoun', 'label' => __('Preferred Pronoun', 'wicket-gf')],
            ['value' => 'attributes.job_title',        'label' => __('Job Title', 'wicket-gf')],
            ['value' => 'attributes.birth_date',       'label' => __('Birth Date', 'wicket-gf')],
            ['value' => 'attributes.language',         'label' => __('Language', 'wicket-gf')],
            ['value' => 'attributes.nickname',         'label' => __('Nickname', 'wicket-gf')],
            ['value' => 'attributes.job_function',     'label' => __('Job Function', 'wicket-gf')],
            ['value' => 'attributes.job_level',        'label' => __('Job Level', 'wicket-gf')],
        ];

        return apply_filters('wicket_gf_mdp_person_profile_fields', $fields);
    }

    /**
     * Organization profile fields (static, filterable).
     *
     * Top-level attributes on PATCH /organizations/{uuid}.
     *
     * @return array<array{value: string, label: string}>
     */
    public function getOrgProfileFields(): array
    {
        $fields = [
            ['value' => 'attributes.legal_name',        'label' => __('Legal Name', 'wicket-gf')],
            ['value' => 'attributes.alternate_name',    'label' => __('Alternate Name', 'wicket-gf')],
            ['value' => 'attributes.type',              'label' => __('Organization Type', 'wicket-gf')],
            ['value' => 'attributes.description',       'label' => __('Description', 'wicket-gf')],
            ['value' => 'attributes.identifying_number', 'label' => __('Identifying Number', 'wicket-gf')],
        ];

        return apply_filters('wicket_gf_mdp_org_profile_fields', $fields);
    }

    /**
     * Organization Type choices discovered from the connected MDP tenant.
     *
     * PATCH /organizations/{uuid} accepts attributes.type as a resource-type
     * slug, so the value is the slug and the label is the tenant's English
     * name (EN canonical for cache stability, matching schema discovery).
     *
     * @return array<array{value: string, label: string}> Empty during failure.
     */
    public function getOrgTypeChoices(): array
    {
        // Cache first, same rationale as getSchemaDiscoveryPayload(): a
        // transient fetch failure must not blank a valid cached list.
        $cached = get_transient(self::CACHE_KEY_ORG_TYPES);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        if (get_transient(self::CACHE_KEY_ORG_TYPES_FAIL)) {
            return [];
        }

        $choices = $this->discoverOrgTypes();

        if ($choices === []) {
            // Empty is ambiguous (no types configured vs no API access).
            // Organizations require a type on create, so a real tenant never
            // has zero; treat empty as failure and fail closed. The shared
            // discovery_failed flag stays untouched: the form-save sanitizer
            // must judge schema discovery, not org type discovery.
            set_transient(self::CACHE_KEY_ORG_TYPES_FAIL, 1, self::CACHE_TTL_FAIL);

            return [];
        }

        $ttl = (int) apply_filters('wicket_gf_mdp_discovery_cache_ttl', self::CACHE_TTL_DEFAULT);
        set_transient(self::CACHE_KEY_ORG_TYPES, $choices, $ttl);

        return $choices;
    }

    /**
     * Fetch the tenant's resource types from the MDP API.
     *
     * The top-level index is the only org type source proven across real
     * tenants, the local fake MDP and account-centre; the MDP admin fills
     * its own org type dropdown from the same unfiltered list. Render-time
     * callers depend on this never throwing. Only slug/name shaped rows
     * are usable; rows lacking both are skipped.
     *
     * @return array<array{value: string, label: string}>
     */
    protected function discoverOrgTypes(): array
    {
        if (!function_exists('wicket_api_client')) {
            return [];
        }

        try {
            $client = wicket_api_client();
            if (!$client) {
                return [];
            }

            $response = $client->get('resource_types');
            // No page params = the API returns the unpaged full collection
            // (paginate() runs only when page_params are present).
            $rows = is_array($response ?? null) ? ($response['data'] ?? []) : [];
            if (!is_array($rows) || $rows === []) {
                return [];
            }

            $types = [];
            foreach ($rows as $row) {
                $attrs = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];

                // The index serves every entity kind (emails, phones,
                // relationships, ...). Real serializers mark each row with a
                // computed resource_type attribute; keep only organization
                // rows. Rows lacking the attribute (fake/legacy serializers)
                // are kept, their name doubles as the slug.
                $kind = (string) ($attrs['resource_type'] ?? '');
                if ($kind !== '' && $kind !== 'organizations') {
                    continue;
                }

                $slug = sanitize_text_field((string) ($attrs['slug'] ?? ''));
                $label = sanitize_text_field((string) ($attrs['name_en'] ?? ''));

                // The fake MDP (and older serializers) ship name only; the
                // name doubles as the slug there, so it keeps both slots.
                if ($slug === '') {
                    $slug = sanitize_text_field((string) ($attrs['name'] ?? ''));
                }
                if ($label === '') {
                    $label = sanitize_text_field((string) ($attrs['name'] ?? ''));
                }

                if ($slug === '' || $label === '') {
                    continue;
                }
                $types[] = ['value' => $slug, 'label' => $label, 'weight' => (int) ($attrs['weight'] ?? 0)];
            }

            usort($types, static fn (array $a, array $b): int => [$a['weight'], $a['label']] <=> [$b['weight'], $b['label']]);

            return array_map(
                static fn (array $t): array => ['value' => $t['value'], 'label' => $t['label']],
                $types
            );
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Fill empty GF choices on fields mapped to the Organization Type.
     *
     * Select/radio fields mapped to org_profile/attributes.type receive the
     * tenant's types when the admin left the choices empty; set choices are
     * respected. During a discovery outage nothing is injected or removed:
     * empty choices stay empty rather than shipping a form that cannot sync.
     *
     * @param array<int, \GF_Field> $fields
     * @return array<int, \GF_Field>
     */
    public function populateOrgTypeChoices(array $fields): array
    {
        $choices = null;

        foreach ($fields as $field) {
            if (!is_object($field)) {
                continue;
            }

            $field_type = $field->type ?? '';
            if (!in_array($field_type, ['select', 'radio'], true)) {
                continue;
            }

            if (empty($field->wicket_enable_mdp_mapping)
                || ($field->wicket_mdp_target_object ?? '') !== 'org_profile'
                || ($field->wicket_mdp_target_field ?? '') !== 'attributes.type') {
                continue;
            }

            if (is_array($field->choices ?? null) && ($field->choices ?? []) !== []) {
                continue;
            }

            if ($choices === null) {
                $choices = $this->getOrgTypeChoices();
                if ($choices === []) {
                    return $fields;
                }
            }

            $field->choices = array_map(
                static fn (array $c): array => ['text' => $c['label'], 'value' => $c['value']],
                $choices
            );
        }

        return $fields;
    }

    /**
     * Contact resource fields (static, filterable).
     *
     * Addresses, phones, emails, and web addresses are fixed MDP related
     * resources (not tenant-configurable schema data), so their targets are
     * static and never blank on a discovery failure. Each target names the
     * contact type it writes: the sync engine updates the entity's existing
     * contact of that type, or creates one when absent. The slugs are the
     * standard Wicket tenant resource types (default_resource_types.yml);
     * a tenant missing one fails visibly at the API.
     *
     * Address types are entity-shared in the MDP; only the default order
     * differs per entity: people lead with home, organizations with work.
     * Both stay listed so a legacy mapping of the other type keeps passing
     * validation.
     *
     * @param string $target_object Contact resource key.
     * @param string $entity_type   'person' or 'organization'; '' keeps the person order.
     * @return array<array{value: string, label: string}>
     */
    public function getContactFields(string $target_object, string $entity_type = ''): array
    {
        $fields_by_object = [
            'addresses' => [
                ['value' => 'addresses.home', 'label' => __('Address (Home)', 'wicket-gf')],
                ['value' => 'addresses.work', 'label' => __('Address (Work)', 'wicket-gf')],
            ],
            'phones' => [
                ['value' => 'phones.work', 'label' => __('Phone (Work)', 'wicket-gf')],
            ],
            'emails' => [
                ['value' => 'emails.work', 'label' => __('Email (Work)', 'wicket-gf')],
            ],
            'web_addresses' => [
                ['value' => 'web_addresses.website', 'label' => __('Website', 'wicket-gf')],
            ],
        ];

        $fields = $fields_by_object[$target_object] ?? [];

        if ($target_object === 'addresses' && $entity_type === 'organization') {
            $fields = array_reverse($fields);
        }

        return apply_filters('wicket_gf_mdp_contact_fields', $fields, $target_object, $entity_type);
    }

    /**
     * Additional Info fields (dynamic discovery via json_schemas API).
     *
     * The MDP API validates each data_field `value` against the schema's
     * JSON Schema, so a target must point at one scalar property inside a
     * schema, not at the schema as a whole. Values use the composite
     * format `data_field.<schema_key>.<property_name>`.
     * Results are cached as a transient for CACHE_TTL seconds.
     *
     * Entity scoping (WWID-3020): a schema applies to an entity only when
     * it is bound to that resource via json_schema_resources. Schemas with
     * no binding predate the scoping data, so they stay offered to both
     * entities rather than blanking legacy tenants' dropdowns.
     *
     * @param string $entity_type 'person' or 'organization'; '' keeps every schema.
     * @return array<array{value: string, label: string}>
     */
    public function getAdditionalInfoFields(string $entity_type = ''): array
    {
        $resource_type = self::ENTITY_RESOURCE_TYPES[$entity_type] ?? '';

        $fields = [];
        foreach ($this->getScalarSchemaProperties() as $prop) {
            $scope = is_array($prop['scope'] ?? null) ? $prop['scope'] : [];
            if ($resource_type !== '' && $scope !== [] && !in_array($resource_type, $scope, true)) {
                continue;
            }

            $label = $prop['label'];

            // Composed at read time, never baked into the cached label:
            // the cache is locale-independent on purpose (see discovery).
            $when = is_array($prop['required_when'] ?? null) ? $prop['required_when'] : null;
            if ($when !== null && isset($when['trigger_label'])) {
                $label .= ' ' . sprintf(
                    __('(required when %1$s is %2$s)', 'wicket-gf'),
                    $when['trigger_label'],
                    $this->format_required_when_value($when['value'] ?? null)
                );
            }

            $fields[] = [
                'value' => $prop['value'],
                'label' => $label,
            ];
        }

        return $fields;
    }

    /**
     * Render a required_when trigger value for the editor label.
     * sprintf('%s') would print booleans as 1/0; the schema means true/false.
     * Non-scalar consts (schema nonsense) render as JSON, not a PHP warning.
     */
    private function format_required_when_value(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }

    /**
     * Map of additional-info target value string to schema property type.
     *
     * Used by the sync engine to cast submitted GF strings to the type the
     * schema expects (booleans/numbers must not be sent as strings).
     *
     * @return array<string, string> value string => 'boolean'|'number'|'integer'|'string'
     */
    public function getPropertyTypeMap(): array
    {
        $map = [];
        foreach ($this->getScalarSchemaProperties() as $prop) {
            $map[$prop['value']] = $prop['type'];
        }

        return $map;
    }

    /**
     * Constraints the sync engine's pre-push validator checks: scalar type
     * always, enum membership when the schema declares one. Rows cached by
     * an older discovery shape carry no enum key and stay unconstrained;
     * unknown schema or property rows are absent, which the validator
     * treats as send-unchanged.
     *
     * @return array<string, array<string, array{type: string, enum?: list<int|string|bool>}>> schema slug => property => constraints
     */
    public function getPropertyConstraints(): array
    {
        $map = [];
        foreach ($this->getScalarSchemaProperties() as $prop) {
            $value = is_string($prop['value'] ?? null) ? $prop['value'] : '';
            if (!str_starts_with($value, 'data_field.')) {
                continue;
            }

            $rest = substr($value, strlen('data_field.'));
            $dot = strpos($rest, '.');
            if ($dot === false || $dot === 0) {
                continue;
            }

            $slug = substr($rest, 0, $dot);
            $property = substr($rest, $dot + 1);
            if ($slug === '' || $property === '') {
                continue;
            }

            $constraints = ['type' => (string) ($prop['type'] ?? '')];
            if (is_array($prop['enum'] ?? null) && $prop['enum'] !== []) {
                $constraints['enum'] = $prop['enum'];
            }
            $map[$slug][$property] = $constraints;
        }

        return $map;
    }

    /**
     * Scalar properties across all JSON Schemas (cached raw discovery).
     *
     * @return array<int, array{value: string, label: string, type: string, required_when: array{trigger: string, value: mixed, trigger_label: string}|null, scope: array<int, string>}>
     */
    protected function getScalarSchemaProperties(): array
    {
        return $this->getSchemaDiscoveryPayload()['properties'];
    }

    /**
     * Map of schema slug to schema UUID (cached raw discovery).
     *
     * Lets the sync engine match legacy data_fields entries that only carry
     * a `$schema` URN instead of `schema_slug`.
     *
     * @return array<string, string> slug => schema UUID
     */
    public function getSchemaIdMap(): array
    {
        return $this->getSchemaDiscoveryPayload()['ids'];
    }

    /**
     * Whether the most recent discovery attempt failed (API unreachable,
     * error response, or preference source unavailable).
     *
     * Consumers must treat an empty field list as "unknown" while this is
     * true: never strip saved mappings based on a failed discovery.
     */
    public function discoveryFailed(): bool
    {
        if ($this->discovery_failed) {
            return true;
        }

        return (bool) get_transient(self::CACHE_KEY_API_FAIL);
    }

    /**
     * Cached discovery payload: scalar properties + slug-to-UUID map.
     *
     * @return array{properties: array<int, array{value: string, label: string, type: string, required_when: array{trigger: string, value: mixed, trigger_label: string}|null, scope: array<int, string>}>, ids: array<string, string>}
     */
    protected function getSchemaDiscoveryPayload(): array
    {
        // Cache first: a fresh cache must survive intermittent fetch failures.
        // The fail flag blanks the payload only when there is nothing cached,
        // otherwise a 60s outage window degrades type casting for live syncs
        // (booleans sent as strings) even though valid schema data exists.
        $cached = get_transient(self::CACHE_KEY_SCHEMAS);
        if (is_array($cached) && isset($cached['properties'], $cached['ids'])) {
            return $cached;
        }

        if (get_transient(self::CACHE_KEY_API_FAIL)) {
            $this->discovery_failed = true;

            return ['properties' => [], 'ids' => []];
        }

        $payload = $this->discoverSchemaFields();

        if ($payload['failed']) {
            $this->discovery_failed = true;
            set_transient(self::CACHE_KEY_API_FAIL, 1, self::CACHE_TTL_FAIL);

            return ['properties' => [], 'ids' => []];
        }

        $ttl = (int) apply_filters('wicket_gf_mdp_discovery_cache_ttl', self::CACHE_TTL_DEFAULT);
        if (!empty($payload['properties'])) {
            set_transient(self::CACHE_KEY_SCHEMAS, $payload, $ttl);
        }

        return $payload;
    }

    /**
     * Preferences fields (dynamic discovery via the communication
     * preferences registry).
     *
     * Discovers available communication sublist keys from the MDP API.
     * Results are cached as a transient for CACHE_TTL seconds.
     *
     * @return array<array{value: string, label: string}>
     */
    public function getPreferencesFields(): array
    {
        // Cache first, same rationale as getSchemaDiscoveryPayload(): a
        // transient fetch failure must not blank a valid cached list.
        $cached = get_transient(self::CACHE_KEY_PREFS);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        if (get_transient(self::CACHE_KEY_API_FAIL)) {
            $this->discovery_failed = true;

            return [];
        }

        $fields = $this->discoverPreferenceFields();

        if ($fields === []) {
            // A healthy API always yields at least the email opt-in, so an
            // empty result can only mean an outage. Treat it as failure so
            // consumers never strip saved preference mappings on one.
            $this->discovery_failed = true;
            set_transient(self::CACHE_KEY_API_FAIL, 1, self::CACHE_TTL_FAIL);

            return [];
        }

        $ttl = (int) apply_filters('wicket_gf_mdp_discovery_cache_ttl', self::CACHE_TTL_DEFAULT);
        set_transient(self::CACHE_KEY_PREFS, $fields, $ttl);

        return $fields;
    }

    /**
     * Force-refresh all cached discovery results.
     *
     * Fetch-first: every family is fetched before any transient changes.
     * Deleting the valid cache first would turn an outage during refresh
     * into a lost cache plus a fail marker, degrading live sync type
     * casting until the API recovers; the state cache-first discovery
     * exists to prevent (WWID-3020 review). On failure nothing is
     * touched and no marker is set: cache-first consumers never consult
     * the fail flags while a valid cache exists.
     *
     * @return bool True when fresh data was written for all families.
     */
    public function refreshCache(): bool
    {
        $schemas = $this->discoverSchemaFields();
        $org_types = $this->discoverOrgTypes();
        $prefs = $this->discoverPreferenceFields();

        if ($schemas['failed'] || $schemas['properties'] === []
            || $org_types === [] || $prefs === []
        ) {
            return false;
        }

        $ttl = (int) apply_filters('wicket_gf_mdp_discovery_cache_ttl', self::CACHE_TTL_DEFAULT);
        set_transient(self::CACHE_KEY_SCHEMAS, $schemas, $ttl);
        set_transient(self::CACHE_KEY_PREFS, $prefs, $ttl);
        set_transient(self::CACHE_KEY_ORG_TYPES, $org_types, $ttl);
        delete_transient(self::CACHE_KEY_ORG_TYPES_FAIL);
        delete_transient(self::CACHE_KEY_API_FAIL);
        $this->discovery_failed = false;

        return true;
    }

    /**
     * Discover scalar properties from the JSON Schemas API endpoint.
     *
     * Fetches GET /json_schemas (with json_schema_resources sideloaded)
     * and walks each schema's root `properties` plus conditionally
     * declared siblings (WWID-3024): properties the schema only defines
     * inside `dependencies` or a root set combinator stay invisible to a
     * top-level walk, so tenants cannot map the very fields their own
     * schema makes conditionally required.
     * Only scalar-typed properties are exposed (string, number, integer,
     * boolean, or an enum with a scalar type). Array/object properties
     * (repeaters) need structural values a single GF field cannot supply
     * and are skipped.
     *
     * Each row carries `scope`: the resource types the schema is bound
     * to via json_schema_resources (WWID-3020); empty when unbound.
     *
     * @return array{properties: array<int, array{value: string, label: string, type: string, required_when: array{trigger: string, value: mixed, trigger_label: string}|null, scope: array<int, string>}>, ids: array<string, string>, failed: bool}
     */
    protected function discoverSchemaFields(): array
    {
        if (!function_exists('wicket_api_client')) {
            return ['properties' => [], 'ids' => [], 'failed' => true];
        }

        try {
            $client = wicket_api_client();
            if (!$client) {
                return ['properties' => [], 'ids' => [], 'failed' => true];
            }

            $response = $client->get('json_schemas?include=json_schema_resources');
            $schemas = $response['data'] ?? [];

            if (empty($schemas) || !is_array($schemas)) {
                // API answered but returned nothing usable. Treat as failure:
                // a tenant with zero schemas is not a real state, and treating
                // it as empty would let the sanitizer wipe saved mappings.
                return ['properties' => [], 'ids' => [], 'failed' => true];
            }

            // Entity scoping (WWID-3020): schema UUID => resource types from
            // the sideloaded json_schema_resources, same walk as the base
            // plugin's SchemaInspector. Rows without a binding leave no entry.
            $scopes = [];
            foreach (is_array($response['included'] ?? null) ? $response['included'] : [] as $record) {
                if (!is_array($record) || ($record['type'] ?? '') !== 'json_schema_resources') {
                    continue;
                }
                $owner = $record['relationships']['json_schema']['data']['id'] ?? null;
                $type = $record['attributes']['resource_type'] ?? null;
                if (is_string($owner) && $owner !== '' && is_string($type) && $type !== '') {
                    $scopes[$owner][$type] = true;
                }
            }

            // A missing sideload silently unscopes every schema: without this
            // marker the old cross-entity leak returns for a full cache cycle.
            if (!isset($response['included'])) {
                error_log('[Wicket GF MDP] json_schemas response had no included resources; entity scoping unavailable this cycle');
            }

            $fields = [];
            $ids = [];
            foreach ($schemas as $schema) {
                $attrs = $schema['attributes'] ?? [];
                $key = $attrs['key'] ?? '';
                if ($key === '') {
                    continue;
                }

                // Record the schema UUID so legacy `$schema`-keyed data_fields
                // entries can be matched during merge.
                $schema_id = is_string($schema['id'] ?? null) ? $schema['id'] : '';
                if ($schema_id !== '') {
                    $ids[sanitize_text_field($key)] = $schema_id;
                }

                // Try to get a human-readable label from ui_schema or fall back to key
                $uiSchema = $attrs['ui_schema'] ?? [];
                // Use English as canonical label source for cache stability.
                // Prevents locale-dependent cache poisoning across admins.
                $language = 'en';

                $schemaLabel = $uiSchema['ui:i18n']['label'][$language]
                    ?? $uiSchema['ui:i18n']['label']['en']
                    ?? $attrs['schema']['title']
                    ?? ucwords(str_replace(['_', '-'], ' ', $key));

                $properties = $attrs['schema']['properties'] ?? [];
                if (!is_array($properties)) {
                    continue;
                }

                [$conditional_rows, $conditional_hints] = $this->conditional_property_definitions(
                    is_array($attrs['schema'] ?? null) ? $attrs['schema'] : [],
                    is_array($uiSchema) ? $uiSchema : []
                );

                $scope = array_keys($scopes[$schema_id] ?? []);

                $seen = [];
                foreach ($properties as $prop_name => $definition) {
                    if (!is_array($definition)) {
                        continue;
                    }

                    $type = $this->resolve_target_type($definition, true);
                    if ($type === null) {
                        continue;
                    }

                    $seen[(string) $prop_name] = true;

                    $propLabel = $definition['title']
                        ?? ucwords(str_replace(['_', '-'], ' ', (string) $prop_name));

                    $fields[] = [
                        'value' => 'data_field.' . sanitize_text_field($key) . '.' . sanitize_text_field((string) $prop_name),
                        'label' => sanitize_text_field($schemaLabel) . ': ' . sanitize_text_field($propLabel),
                        'type'  => $type,
                        'required_when' => $conditional_hints[(string) $prop_name] ?? null,
                        'scope' => $scope,
                        'enum' => $this->property_enum($definition),
                    ];
                }

                // Root definitions win: a conditional branch definition of an
                // already-exposed property is skipped, not merged. Branch
                // requirements still annotate the root row via the hints.
                foreach ($conditional_rows as [$prop_name, $definition, $type, $required_when]) {
                    $prop_name = (string) $prop_name;
                    if (isset($seen[$prop_name])) {
                        continue;
                    }
                    $seen[$prop_name] = true;

                    // Conditional rows may use the ui_schema label: tenants
                    // name registration-style fields there, not in the branch
                    // definition, and the root loop's labeling must stay
                    // unchanged (WWID-3024 review).
                    $propLabel = $definition['title']
                        ?? ($uiSchema[$prop_name]['ui:i18n']['label']['en'] ?? null)
                        ?? ucwords(str_replace(['_', '-'], ' ', $prop_name));

                    $fields[] = [
                        'value' => 'data_field.' . sanitize_text_field($key) . '.' . sanitize_text_field($prop_name),
                        'label' => sanitize_text_field($schemaLabel) . ': ' . sanitize_text_field($propLabel),
                        'type'  => $type,
                        'required_when' => $required_when,
                        'scope' => $scope,
                        'enum' => $this->property_enum($definition),
                    ];
                }
            }

            return ['properties' => $fields, 'ids' => $ids, 'failed' => false];
        } catch (\Throwable $e) {
            return ['properties' => [], 'ids' => [], 'failed' => true];
        }
    }

    /**
     * Enum values a property declares, or null when unconstrained.
     *
     * Non-scalar members drop: the pre-push validator compares submitted
     * scalars strictly, and a schema enum of objects has no member a GF
     * field can submit.
     *
     * @return list<int|string>|null
     */
    private function property_enum(array $definition): ?array
    {
        $enum = $definition['enum'] ?? null;
        if (!is_array($enum) || $enum === []) {
            return null;
        }

        $values = [];
        foreach ($enum as $entry) {
            if (is_scalar($entry)) {
                $values[] = $entry;
            }
        }

        return $values === [] ? null : $values;
    }

    /**
     * Target type for a property definition, or null when unmappable.
     *
     * Enum-only definitions infer 'string' only for root declarations:
     * conditional branches repeat the trigger property as enum-without-type
     * on purpose, and inferring there would retype the root boolean row as
     * string and break boolean casting for live syncs.
     */
    private function resolve_target_type(array $definition, bool $infer_enum_as_string): ?string
    {
        $type = is_string($definition['type'] ?? null) ? $definition['type'] : '';
        if (isset($definition['enum']) && $type === '') {
            if (!$infer_enum_as_string) {
                return null;
            }

            $type = 'string';
        }

        // Array-of-scalar properties (multi-select style) are mappable: GF
        // submits the checked set and MDP validates it against the schema.
        // Array-of-object repeaters stay out of scope (WWID-812).
        if ($type === 'array') {
            $items_type = $definition['items']['type'] ?? null;
            if (is_string($items_type) && in_array($items_type, ['string', 'number', 'integer', 'boolean'], true)) {
                return 'array';
            }

            return null;
        }

        return in_array($type, ['string', 'number', 'integer', 'boolean'], true) ? $type : null;
    }

    /**
     * Property definitions the schema declares only conditionally.
     *
     * Walks draft-04 `dependencies` (object form: trigger => schema) and the
     * schema root's set combinators. Array-form dependencies only name
     * required siblings and carry no definitions. `if/then` is not walked:
     * no tenant seed uses it yet (YAGNI).
     *
     * @return array{0: array<int, array{0: string, 1: array<string, mixed>, 2: string, 3: array{trigger: string, value: mixed, trigger_label: string}|null}>, 1: array<string, array{trigger: string, value: mixed, trigger_label: string}>} Rows, plus hints keyed by property name; hints may outlive rows when the sibling is declared at the root.
     */
    private function conditional_property_definitions(array $schema, array $uiSchema): array
    {
        $typed = [];
        $definitions = [];
        $hints = [];

        // First typed branch wins the row definition. Requirements are read
        // per branch, not per property declaration: a branch may require a
        // sibling it does not redeclare. Same-trigger values join in walk
        // order; a different trigger keeps the first hint.
        $collect = function (array $source, ?string $trigger) use (&$typed, &$definitions, &$hints, $uiSchema): void {
            $props = is_array($source['properties'] ?? null) ? $source['properties'] : [];
            $required = is_array($source['required'] ?? null) ? array_map('strval', $source['required']) : [];

            foreach ($props as $prop_name => $definition) {
                $prop_name = (string) $prop_name;
                if (!is_array($definition) || isset($typed[$prop_name])) {
                    continue;
                }

                $type = $this->resolve_target_type($definition, false);
                if ($type === null) {
                    continue;
                }
                $typed[$prop_name] = true;
                $definitions[$prop_name] = [$definition, $type];
            }

            if ($trigger === null) {
                return;
            }
            foreach ($required as $prop_name) {
                if ($prop_name === $trigger) {
                    continue;
                }
                if (!isset($hints[$prop_name])) {
                    $when = $this->conditional_required_when($trigger, $props, $uiSchema);
                    if ($when !== null) {
                        $hints[$prop_name] = $when;
                    }
                    continue;
                }
                if ($hints[$prop_name]['trigger'] === $trigger) {
                    $this->merge_required_when_value($hints[$prop_name], $trigger, $props, $uiSchema);
                }
            }
        };

        foreach (is_array($schema['dependencies'] ?? null) ? $schema['dependencies'] : [] as $trigger => $dependency) {
            $trigger = (string) $trigger;
            if (!is_array($dependency)) {
                continue;
            }

            $collect($dependency, $trigger);
            foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
                foreach (is_array($dependency[$keyword] ?? null) ? $dependency[$keyword] : [] as $branch) {
                    if (is_array($branch)) {
                        $collect($branch, $trigger);
                    }
                }
            }
        }

        // Root combinator branches have no dependency trigger, so their
        // properties get no required_when; they stay exposure-only.
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                if (is_array($branch)) {
                    $collect($branch, null);
                }
            }
        }

        $out = [];
        foreach ($definitions as $prop_name => [$definition, $type]) {
            $out[] = [$prop_name, $definition, $type, $hints[$prop_name] ?? null];
        }

        return [$out, $hints];
    }

    /**
     * required_when payload for a sibling required in a dependency branch,
     * or null when the branch defines no trigger value.
     *
     * Const and single-value enums keep their raw value (read-time
     * formatting must see booleans); multi-value enums join formatted
     * values so the hint reads "a / b", not "a".
     */
    private function conditional_required_when(string $trigger, array $props, array $uiSchema): ?array
    {
        $trigger_def = is_array($props[$trigger] ?? null) ? $props[$trigger] : [];
        $value = $trigger_def['const'] ?? null;
        if ($value === null && is_array($trigger_def['enum'] ?? null) && $trigger_def['enum'] !== []) {
            $enum = array_values($trigger_def['enum']);
            $value = count($enum) === 1
                ? $enum[0]
                : implode(' / ', array_map($this->format_required_when_value(...), $enum));
        }

        if ($value === null) {
            return null;
        }

        return [
            'trigger' => $trigger,
            'value' => $value,
            'trigger_label' => $this->conditional_trigger_label($trigger, $trigger_def, $uiSchema),
        ];
    }

    /**
     * Fold a second branch's trigger value into an existing hint for the
     * same trigger. Raw single values stay raw until a second value
     * arrives; repeated values dedupe, including segments of overlapping
     * multi-value enums.
     */
    private function merge_required_when_value(array &$hint, string $trigger, array $props, array $uiSchema): void
    {
        $when = $this->conditional_required_when($trigger, $props, $uiSchema);
        if ($when === null) {
            return;
        }

        $new = $this->format_required_when_value($when['value']);
        $segments = is_string($hint['value'])
            ? explode(' / ', $hint['value'])
            : [$this->format_required_when_value($hint['value'])];

        $added = false;
        foreach (explode(' / ', $new) as $segment) {
            if (!in_array($segment, $segments, true)) {
                $segments[] = $segment;
                $added = true;
            }
        }
        if ($added) {
            $hint['value'] = implode(' / ', $segments);
        }
    }

    /**
     * Display label for a dependency trigger property.
     *
     * ui_schema first (English canonical), then the branch definition's
     * title, then the property name itself.
     */
    private function conditional_trigger_label(string $trigger, array $trigger_def, array $uiSchema): string
    {
        $label = $uiSchema[$trigger]['ui:i18n']['label']['en']
            ?? $uiSchema[$trigger]['ui:i18n']['title']['en']
            ?? null;
        if (is_string($label) && $label !== '') {
            return $label;
        }

        $title = is_string($trigger_def['title'] ?? null) ? $trigger_def['title'] : '';
        if ($title !== '') {
            return $title;
        }

        return ucwords(str_replace(['_', '-'], ' ', $trigger));
    }

    /**
     * Discover preference fields from the MDP communication preferences
     * registry.
     *
     * The registry is the only source whose sublist keys the MDP accepts
     * on PATCH when its feature flag is on. A registry endpoint failure
     * or an empty registry (flag off, where legacy placeholder sublist
     * keys remain writable) falls back to sampling a person record.
     *
     * @return array<array{value: string, label: string}>
     */
    protected function discoverPreferenceFields(): array
    {
        if (!function_exists('wicket_api_client')) {
            return [];
        }

        try {
            $client = wicket_api_client();
            if (!$client) {
                return [];
            }

            try {
                $fields = $this->discoverPreferencesFromRegistry($client);
            } catch (\Throwable $e) {
                return $this->discoverPreferencesFromPerson($client);
            }

            if ($fields !== null) {
                return $fields;
            }

            // Null means the registry feature is off, and the server still
            // accepts the legacy placeholder sublist keys there. Keep the
            // person sample so existing mappings keep validating.
            return $this->discoverPreferencesFromPerson($client);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Parse the communication preferences registry into field options.
     *
     * GET communication_preferences/available returns the tenant's
     * registry ordered by weight; parent rows with children expand into
     * one option per child, labeled "Child (Parent)". An empty registry
     * means the tenant communication_preferences feature is off, not a
     * misconfiguration: the server still accepts the legacy placeholder
     * sublist keys there, so the return is null and the caller falls
     * back to the person sample to keep existing mappings valid. Labels
     * use the English description as the canonical source to keep the
     * shared cache locale-stable.
     *
     * @param mixed $client Wicket API client instance.
     * @return array<array{value: string, label: string}>|null Null when the registry has no rows.
     */
    protected function discoverPreferencesFromRegistry($client): ?array
    {
        $response = $client->get('communication_preferences/available?include=children');

        $rows = is_array($response['data'] ?? null) ? $response['data'] : [];

        if ($rows === []) {
            return null;
        }

        // Children ride the JSON:API `included` envelope, not the parent row.
        $included = [];
        foreach (is_array($response['included'] ?? null) ? $response['included'] : [] as $row) {
            if (is_array($row) && isset($row['id'])) {
                $included[(string) $row['id']] = $row;
            }
        }

        $fields = [];
        $seen = [];
        $email_label = '';

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            // The endpoint returns every row flat, children included; each
            // child is owned by its parent's pass below, not this one.
            $parent_link = $row['relationships']['parent']['data'] ?? null;
            if (!empty($parent_link)) {
                continue;
            }

            $attrs = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];
            $key = (string) ($attrs['sublist_key'] ?? '');
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $label = $this->registry_row_label($attrs, $key);

            if ($key === 'email') {
                $email_label = $label;
                continue;
            }

            $child_refs = $row['relationships']['children']['data'] ?? [];
            if (is_array($child_refs) && $child_refs !== []) {
                $emitted = 0;

                foreach ($child_refs as $child_ref) {
                    $child = $included[(string) ($child_ref['id'] ?? '')] ?? null;
                    $child_attrs = is_array($child['attributes'] ?? null) ? $child['attributes'] : [];
                    $child_key = (string) ($child_attrs['sublist_key'] ?? '');
                    if ($child_key === '' || isset($seen[$child_key])) {
                        continue;
                    }
                    $seen[$child_key] = true;
                    $emitted++;

                    $fields[] = [
                        'value' => 'communications.sublists.' . sanitize_text_field($child_key),
                        'label' => sanitize_text_field($this->registry_row_label($child_attrs, $child_key) . ' (' . $label . ')'),
                    ];
                }

                // Child rows missing from `included`: offer the parent key
                // (the server accepts it) rather than dropping the item.
                if ($emitted === 0) {
                    $fields[] = [
                        'value' => 'communications.sublists.' . sanitize_text_field($key),
                        'label' => sanitize_text_field($label),
                    ];
                }

                continue;
            }

            $fields[] = [
                'value' => 'communications.sublists.' . sanitize_text_field($key),
                'label' => sanitize_text_field($label),
            ];
        }

        // The email opt-in exists on every person record regardless of the
        // registry, so it is offered even when the registry has no email row.
        array_unshift($fields, [
            'value' => 'communications.email',
            'label' => sanitize_text_field($email_label !== '' ? $email_label : __('Email Opt-in', 'wicket-gf')),
        ]);

        return $fields;
    }

    /**
     * English-canonical label for one registry row.
     *
     * @param array  $attrs Row attributes.
     * @param string $key   Row sublist key.
     * @return string
     */
    private function registry_row_label(array $attrs, string $key): string
    {
        return (string) ($attrs['description_en'] ?? '')
            ?: (string) ($attrs['description'] ?? '')
            ?: ucwords(str_replace(['_', '-'], ' ', $key));
    }

    /**
     * Discover preference fields by examining a person's communications data.
     *
     * Fallback when the registry endpoint is unavailable.
     *
     * @param mixed $client Wicket API client instance.
     * @return array<array{value: string, label: string}>
     */
    protected function discoverPreferencesFromPerson($client): array
    {
        // Try to get current user's person UUID
        $person_uuid = function_exists('wicket_current_person_uuid')
            ? wicket_current_person_uuid()
            : null;

        if (empty($person_uuid)) {
            return [];
        }

        try {
            // Raw GET, not the SDK fetch helper: the SDK model throws on some
            // person payloads, and we only need the attributes object.
            $response = $client->get("people/$person_uuid");
            $person_array = is_array($response) ? $response : wicket_convert_obj_to_array($response);

            $communications = $person_array['data']['attributes']['data']['communications'] ?? [];
            $sublists = $communications['sublists'] ?? [];

            if (!is_array($sublists)) {
                $sublists = [];
            }

            $fields = [];

            // Email preference
            if (array_key_exists('email', $communications)) {
                $fields[] = [
                    'value' => 'communications.email',
                    'label' => __('Email Opt-in', 'wicket-gf'),
                ];
            }

            // Each sublist key becomes a preference option
            foreach (array_keys($sublists) as $key) {
                $fields[] = [
                    'value' => 'communications.sublists.' . sanitize_text_field((string) $key),
                    'label' => sanitize_text_field(ucwords(str_replace(['_', '-'], ' ', (string) $key))),
                ];
            }

            return $fields;
        } catch (\Exception $e) {
            return [];
        }
    }
}
