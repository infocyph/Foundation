# DBLayer schema semantic certification handoff

Status: BLOCKED — DBLayer branch creation returned HTTP 403 (Resource not accessible by integration). No DBLayer changes or PR created. Foundation must not activate the target installer while native semantic evidence is incomplete.

Baseline DBLayer main 6004f892f212f63bfd67ae6d7e1605c42acdcae3 (consumer dependency 6.41.1). Source inventory: SchemaIndexCatalog blob b8f1043ee7c6b8d8f2041031beb1d2e52620f888; SchemaCheckCatalog blob f2288ca985bb2d3b19ea44b28619911bf0bef2bf; SchemaManager at the same pinned baseline.
Engineering contract: [PHPForge principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), reviewed blob c1f68be02b22a4d3377b7be91f563b12e7f68955.

## Findings and acceptance

| ID | Native DBLayer work | State |
| --- | --- | --- |
| DBL-SEM-01 | Index member semantic inspection: collation, operator class/method, ordering, null uniqueness and visibility where applicable; explicit unknown state | Open |
| DBL-SEM-02 | Compare simple declared indexes against native semantics including primary keys, reject missing/ambiguous/unusable/partial/expression/prefix mismatch | Open |
| DBL-SEM-03 | Native compiler expectations for SQLite exact CHECK inventory, bounded binary and implicit engine constraints | Open |
| DBL-SEM-04 | Restricted network CHECK equivalence contract, exact/mismatch/unsupported evidence, no unsafe SQL rewriting | Open |
| DBL-SEM-05 | Positive/negative native catalog tests on all five engines, namespace/prefix and permissions, malformed/unknown metadata | Open |
| DBL-SEM-06 | Public API docs, mandatory QA and analysis PHP 8.4–8.6, released dependency and Foundation exact-head consumer verification | Open |

SQLite: pragma_index_xinfo coll/desc/key and pragma_index_list origin/partial, column vs index collation, implicit rowid PK. MySQL/MariaDB: information_schema.statistics INDEX_TYPE, COLLATION (direction, not character collation), column character collation, prefix and visibility/ignored state as supported. PostgreSQL: pg_index.indcollation, indclass, indoption, indnullsnotdistinct, pg_opclass and pg_am; exact collation namespace, default operator class, key vs included member. SQL Server: sys.indexes.type, is_unique, is_disabled, is_hypothetical, has_filter, ignore_dup_key; sys.index_columns and sys.columns.collation_name. Unknown evidence never inferred from driver alone.

CHECK native catalogs expose expression text, name and available enabled/validated flags; PostgreSQL pg_get_constraintdef, MySQL/MariaDB CHECK_CLAUSE and SQL Server definition can rewrite expressions. SQLite stored expression bytes are available. Require a supported structured subset, preserve grouping, casts, literals, NULL three-valued logic and collation; reject unsupported transformations. Never execute catalog-provided expressions or claim proof from sampled rows. If native canonicalization needs temporary DDL, it must be isolated and explicit, not a production readiness path. Include implicit bounded-binary and MariaDB JSON validity constraints.

Do not silently change existing result shapes; use a documented native contract. No duplicate Foundation schema engine, request-path metadata queries, gate weakening or automatic repair. Native read-only writer and namespace ownership preserved. Each batch tracked with tests, exact-head GitHub Actions acceptance. Foundation retains ready=false until both native semantic blockers qualify; legacy migration and service integration remain separate.

Suggested DBLayer branch feature/schema-semantic-verification, base main. Creation attempted and denied by current connector. No version or release target assigned.
