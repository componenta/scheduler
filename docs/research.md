# Research and design decisions

Research reviewed 2026-12-04 before implementation. Documentation rather than
unverified implementation behavior is the basis for the comparison.

| Source | Relevant design | Decision |
| --- | --- | --- |
| [Symfony Scheduler](https://symfony.com/doc/current/scheduler.html) | Stateful recurrence, replay of missed runs or only latest, schedule-level locking | Separate trigger evaluation from persistent progress; allow explicit coalescing; no dependency on Symfony Messenger. |
| [Laravel Scheduler](https://laravel.com/docs/13.x/scheduling) | Fluent schedules, overlap prevention, one-server operation, timezone caveats | Calendar convenience constructors, explicit timezone; do not make a cache mutex substitute for transactional staging or worker exclusion. |
| [APScheduler user guide](https://apscheduler.readthedocs.io/en/master/userguide.html) | Scheduling vs. jobs, coalescing, late starts and worker concurrency | Distinguish occurrence selection from delivery and worker deadlines. The master guide is a design reference, not a claim about a stable released version. |
| [Quartz 2.3 CronTrigger tutorial](https://www.quartz-scheduler.org/documentation/quartz-2.3.0/tutorials/tutorial-lesson-06.html) | Misfire strategies (skip, fire once, catch up) | Explicit CatchUp, Latest and Skip with documented grace semantics; do not inherit hidden smart defaults. |
| [Kubernetes CronJob](https://kubernetes.io/docs/concepts/workloads/controllers/cron-jobs/) | Start deadlines, overlap policies and approximate scheduling | Do not claim exactly-once; separate admission from execution and use stable occurrence IDs. |
| [cron-expression](https://packagist.org/packages/dragonmantank/cron-expression) | Mature PHP parser, next/previous lookup, advanced extensions | Initial core supports bounded five-field grammar with explicit DST semantics, not full compatibility. A future adapter can expose extended grammar without changing ScheduleInterface. |
| [crontab(5)](https://man7.org/linux/man-pages/man5/crontab.5.html) | Five fields, named days/months, day OR semantics, skipped/repeated times | Adopt a documented classic subset; do not emulate OS-specific execution or daemon behavior. |
| [Transactional outbox](https://docs.aws.amazon.com/prescriptive-guidance/latest/cloud-design-patterns/transactional-outbox.html) | Atomic state/outbox write, idempotent downstream processing | Cursor and occurrence must be committed atomically. Delivery retries preserve ID. |
| [PSR-20](https://www.php-fig.org/psr/psr-20/) | ClockInterface | Clock dependency is injected; no custom civil-time clock abstraction. |

## Project-specific guidance reviewed

- [PHP Pro 1.0.0](https://github.com/Shelamkoff/skills/blob/master/php-pro/SKILL.md), relevant references for interface properties, type and failure contracts, SOLID, testing, date representation: strict types, readonly snapshots, side effects as methods, no framework dependency, PSR-20, exact bounds.
- [Design Software Interfaces 1.2.1](https://github.com/Shelamkoff/design-software-interfaces/blob/master/skills/design-software-interfaces/SKILL.md), contract design, architecture, verification and failure contracts: identify each owner, explicit outcomes and effects, derive acceptance cases, exercise concurrent and failure scenarios.
- [Componenta Clock](https://github.com/componenta/clock), [Queue](https://github.com/componenta/queue) and [Retry](https://github.com/componenta/retry) README/Composer manifests: PSR-20 interoperability and separation of core from integrations. No assumption of exact released queue/clock adapter versions is introduced.

Separate testing/TDD skill files were not discoverable in the accessible skill
repositories. The implementation therefore used the accessible PHP Pro testing
reference and Design Software Interfaces verification reference, followed by
actual red/green standalone tests. This is not a claim to have applied unseen
skill files or to have fully audited every source reference.

## Packages

`componenta/scheduler` is the only implemented package in this preview.
`scheduler-cycle` (durable atomic store), `scheduler-queue` (stable occurrence
publication), `scheduler-cqrs`, `scheduler-console`, `scheduler-app` are intended
separate integrations. Queue and idempotency are consumed rather than duplicated.
A cron dependency is intentionally not required by the initial numeric calendar
engine; a full extended cron adapter needs independent compatibility tests.
