# Pimcore Studio Backend Bundle

## Review guidelines

Apply these guidelines to changes in PHP or in the bundle's runtime behaviour.
Follow affected callers, Symfony configuration, request and response schemas,
tests, and documentation across file boundaries.

### Findings

- When the PR description explicitly closes an issue, compare the issue’s
  requested outcome with the diff. Report a verified mismatch once in the
  review summary. Leave ordinary mentions and inaccessible issues unscored.
- Use the PR title, description, and discussion to understand the intended
  behaviour. Verify it against the diff and relevant repository code.
- Report actionable issues introduced or exposed by the PR, including P2
  findings with concrete impact. Anchor each finding to the narrowest relevant
  changed line range. Explain what fails, under which conditions, and how to
  address it. State material verification gaps in the summary.
- Skip unrelated legacy issues, formatting, and routine diagnostics covered
  by CI. Report correctness, security, and compatibility defects even when
  static analysis passes.

### Review summary

- Include a concise "What changed in this PR" section in the review
  summary, even when no actionable findings are identified.
- Derive the summary from the actual diff rather than repeating the
  PR description. Explain the purpose, the main behavioural changes
  and the affected components.
- Highlight changes to public APIs, compatibility, security guarantees,
  persisted data and external dependencies where relevant.
- Include a compact table of changed files and their purpose. Group
  related files, generated files and translations where appropriate.
- Keep the change summary separate from review findings and
  verification gaps. Use a collapsible Markdown section where supported.

### Behaviour and API compatibility

- For live copies, trace shared mutable children through target writes and
  lazy reads after identity changes. Check whether getters replace unset
  settings with defaults on save. Report only observable source mutation
  or a change to data the operation promises to preserve.
- When a guard spans nested reads, compare each read's source and effective
  locale with the guard's inputs. Show a permitted or forbidden result that
  changes, including when a locale is implicit.
- For discovery or queries inside repeated calls, trace a real caller and
  account for batching, caching and permission order. Distinguish extra
  calls from measured latency.
- When a development branch replaces a released dependency, check whether
  the required APIs exist in the supported release. Identify an affected
  release path before treating an integration constraint as a blocker.
- When a write restriction changes, trace update and patch through each
  affected nested adapter. For replacement objects, check what happens to
  existing protected values when submitted unchanged, changed or omitted.
  Verify that editable siblings still save. Require preservation only where
  the operation retains the same item and the contract requires it.
- When public documentation names a key supplied through a constant, resolve
  its value in the supported dependency versions and check when it is
  populated. If multiple sources write the same key, trace which value reaches
  the consumer when both are set and when one is absent. Report a mismatch
  only for a verified execution path.
- When an update selects a dependency from optional configuration, check what
  happens when a caller clears an existing value. Trace any fallback lookup
  before saving. Flag a failure only if the contract allows clearing the value
  and the lookup can block the update or change persisted state unexpectedly.
- Check the original failure across affected routes, callers, and execution
  paths. Keep shared rules in the service, hydrator, or other component that
  owns them. Flag duplicated rules when their behaviour can diverge.
- Compare OpenAPI declarations with actual request validation, serialization,
  responses, and errors. Check status codes, required fields, nullability,
  DTO shapes, and events. Name the affected Studio client or integration
  when reporting a compatibility break.
- When changing the implementation behind a public service, interface or
  extension point, check whether existing consumers outside the repository
  retain the behavioural and security guarantees of the previous
  implementation, such as validation, sanitization or read-only restrictions
  it enforced. Migrating all in-repository callers does not establish
  compatibility for external consumers. Distinguish demonstrated regressions
  from risks that depend on external usage.
- For persisted or cached data, follow write, rename, and delete paths through
  cleanup and invalidation. Verify what later requests and workers see.
  Check that PHP validation matches persisted constraints, including character
  versus byte limits.
- For observable changes, check the relevant API documentation or the
  [upgrade notes](doc/02_Installation_and_Configuration/05_Upgrade.md) on the
  target branch. For schema changes, check fresh installation and upgrade paths.
- Where a change introduces or modifies locking, transactions or concurrency
  control, compare the order in which every affected read and write path
  acquires locks. Trace at least two concurrent operations against the same
  resource. Check for deadlocks, lost updates, stale reads and assumptions
  about transaction isolation.
- Where an operation modifies shared state, a runtime cache or a registry
  before it completes, trace what remains observable if it fails partway
  through. Check that exceptions, timeouts, cancellation and retries restore
  the previous valid state or remove incomplete entries.
- Verify recovery instructions against the actual behaviour of the public
  API, including caching, transaction isolation and retry semantics. A
  documented recovery path must obtain the fresh state it depends on and
  allow the caller to complete the operation successfully.
- When a change introduces or modifies user-facing translations, check
  each affected locale against its own linguistic conventions and existing
  terminology, including capitalization, grammar, pluralization and
  interpolation. Do not assume that conventions from the source language
  apply to every locale. Treat demonstrable language errors as user-facing
  defects. Group equivalent findings across locales into a single comment
  where practical.
- Where a count, quota or item limit gates an action, check behaviour
  below, at and above the limit, including existing data after a limit
  reduction. A strict equality guard (`=== max`) can re-enable additions
  once the count exceeds the maximum. Expect `>=` or equivalent logic
  for active limits. Preserve unlimited settings and the ability to
  reduce excess values. Compare with previous behaviour before calling
  it a regression.
- When a PR updates a documented value repeated across the repository,
  such as a maintenance branch or supported-version list, check all
  active references, including `CONTRIBUTING.md` and the PR template.
  Flag each stale reference by file and line when it gives contradictory
  instructions for the same action. Exclude historical examples and
  rules specific to other branches or versions.

### Regression tests

- Check direct calls in ported tests against target signatures, including
  defaults, variadic arguments and helpers. Identify the assertion a
  mismatch invalidates.
- For separately guarded paths, check restoration after failure. Verify
  that an unrelated exception cannot satisfy a rejection or partial-state
  assertion and that teardown restores global services even if initially null.
- Check whether a routed action could use the wrong permission and still
  pass all tests. Accept equivalent coverage at another layer.
- For filtered exports, test representative retained and excluded values.
  Require an exact key set only for a fixed contract. When spreadsheet
  values or types must survive serialization, check representative cells
  after reading the file back unless equivalent coverage exists.
- Check that the regression test would fail on the previous implementation.
  Inspect the Codeception suite, fixtures, and required services, including
  database setup for tests that persist data. Use the narrowest layer that
  exercises the actual failure, with API coverage when the HTTP contract or
  framework wiring is the behaviour under test.
- Check assertions for the observable result and resulting state. For
  permission changes, look for allowed and denied cases with appropriately
  scoped users. Distinguish tests inspected from tests actually executed.
- Where correctness depends on concurrency, cache state or failure recovery,
  expect regression coverage that exercises the relevant sequence of
  operations. Include warm and cold caches, partial failures, retries and
  competing transactions where applicable. Verify the resulting state and
  what subsequent callers observe.
- When an existing regression test is modified or removed, establish which
  previously supported behaviour it protected. Flag changes that make the
  test pass by avoiding the original scenario unless the underlying
  behaviour is deliberately changed and documented.

### PHP and Symfony

- Require `declare(strict_types=1);` in new PHP files and typed signatures
  compatible with inherited and public contracts. Follow the PHP and dependency
  constraints in the target branch's `composer.json`.
- Use the narrowest visibility. Prefer final classes, `@internal` for new
  classes outside the public API, interface dependencies, constructor
  injection, and `readonly` where the lifecycle permits it.
- Declare new public constants only in interfaces. Check compatibility before
  proposing to move or remove an existing public constant. Prefer enums for
  closed sets and immutable value objects for internal invariants while
  preserving public boundary contracts.
- Use guard clauses and explicit checks where PHP would conflate distinct
  values. Catch specific exceptions where recovery is possible and preserve
  the original when wrapping it. Reserve `Throwable` for boundaries that
  deliberately handle all failures.
- Bind DBAL values as parameters. Validate or allowlist dynamic identifiers
  and quote them with `quoteIdentifier()`. Keep a single placeholder style
  per query.

### Security-sensitive changes

- For delegated privileges, compare the effective grants the caller may
  assign with those actually saved or copied. Include scoped lists, retained
  roles and the meaning of empty values before reporting excess access or
  a false denial.
- Check field paths against the producer's key format. Test a restricted
  segment and a supported field or nested attribute with the same spelling.
- If authorization follows a lookup, compare denied responses for existing
  and absent targets. Flag only disclosure or a documented contract break.
- Trace the export user and locale through changed adapters and delegates.
  Verify that the checked value is the one serialized. Show a concrete
  caller and differing inputs before reporting a mismatch.
- Consult the [Studio Backend threat model](doc/security/threat-model.md) for the trust
  boundaries affected by the diff. Verify the controls and configuration
  against the reviewed branch.
- Trace the initiating identity from the effective Symfony authentication
  path to the permission check and final response or side effect. For element
  operations, check the target, action, workspace, and relevant source and
  destination permissions. Include batch, asynchronous, or alternate entry
  points where they share the changed behaviour.
- For OAuth, MCP, uploads, downloads, exports, or other sensitive boundaries,
  check the relevant scope, validation, and disclosure rules where the feature
  exists on the target branch. Describe the affected path and concrete impact.
  Request maintainer review for material security assumptions that remain
  unverified.
