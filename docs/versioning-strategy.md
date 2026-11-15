# Versioning Strategy

This document explains how we should talk about versions across AssegaiPHP.

The main goal is simple:

- users should have one clear answer to "what version of Assegai am I on?"
- every first-party module shares the same major and minor release line
- the CLI should report version information in a way that matches reality

## The problem

Right now each repository has its own package version.

That is normal at the Composer package level, but it creates two kinds of confusion:

- users often mean the framework version when they say "Assegai version"
- maintainers can end up with package versions that drift away from the release milestone story

We need one shared language.

## The shared language

Use these terms consistently.

### Assegai version

When we say "Assegai version", we mean the installed version of:

- `assegaiphp/core`

That is the framework version for an app.

### CLI version

When we say "CLI version", we mean the version of:

- `assegaiphp/console`

This is the tool the developer is currently running.

### Package version

When we say "package version", we mean the version of an individual Composer package such as:

- `assegaiphp/orm`
- `assegaiphp/events`
- `assegaiphp/auth`
- `assegaiphp/common`

### Release line

When we say "release line", we mean the milestone line we are shipping across the framework, such as:

- `0.8.x`
- `0.9.x`
- `1.0.x`

## The rule for users

For user-facing communication:

- the framework version is the `assegaiphp/core` version
- the CLI version is the `assegaiphp/console` version
- the CLI should report both when it can

That means:

- `assegai --version` should report the running CLI version
- `assegai version` should report the running CLI version and the target app's Assegai version
- `assegai info` should report both too when it is pointed at a valid app workspace

## The rule for milestone releases

All first-party libraries, modules, Console and Starter share the same `A.B` in
`A.B.X`. Changing either `A` or `B` requires a coordinated release across every
module, including modules with no runtime changes. Patch versions may differ.

Andrew stated this rule on 15 November 2026. Historical independent versions,
small package size and absence from a milestone's feature list grant no exception.
An individual repository cannot advance the shared major or minor on its own.

Examples:

- `0.8.0` = OpenSwoole runtime foundations
- `0.9.0` = ORM stability rewrite
- `0.10.0` = configurable authentication failure handling and complete exception-filter lifecycle
- likely `1.0.0+` = entity-driven database sync
- likely `1.0.0+` = application runtime contexts and scheduling
- `1.0.0` = confidence release

For example, a coordinated `0.11.x` line requires every first-party module on
`0.11.x`; Core `0.11.0` with ORM `0.10.2` is an incomplete transition. A shared
line can contain Core `0.11.1` and ORM `0.11.3` because their major and minor agree.

## Module coverage

The canonical membership is [framework-modules.json](../meta/framework-modules.json).
It accounts for Attributes, Auth, Beanstalkd, CMS, Collections, Common, Console,
Core, Events, Forms, ORM, RabbitMQ, Starter, Util and Validation. Verify it against
the active repository and published vendor catalogs for each release. New modules
must be included before their first publication; an unknown package requires
explicit classification rather than automatic exclusion.

An application such as the framework website consumes the coordinated packages
and has its own documentation and deployment obligations. It is included in
release readiness even though it is not a framework library.

Patch releases may ship independently within the agreed `A.B`:

- do not silently break the active framework line
- keep Composer constraints honest
- keep repo health metadata honest
- update the framework packages that depend on them when a new version becomes the expected baseline

Existing version drift must be reported to Andrew with the exact published
versions and constraints. Agree the correction and shared target before changing
versions. Preserve published tags and releases; do not invent exceptions,
relabel history, downgrade dependencies or claim the transition is complete.

## What to do before each milestone release

Before tagging a milestone release:

1. Agree the shared target `A.B` with Andrew and coordinate every module owner.
2. Record every module's current published version, planned version, dependent
   constraints, checks, release notes and owner readiness. Include unchanged
   modules; an unaccounted module blocks the major/minor release.
3. Coordinate with the AssegaiPHP Website owner before declaring release
   readiness. Prepare versioned guides, upgrade notes, the updates-advisor path,
   release article and relevant navigation/search checks for shipped behavior.
4. Verify the complete dependency plan and Console's version/update reporting.
   A compatibility table that permits different `A.B` values does not satisfy
   the shared release rule. Unpublished target packages must not become live
   installation recommendations.
5. Verify package checks and Website preparation before the first release tag.
   Andrew owns release branches, tags and releases; repository publishing still
   requires its separately scoped authorization.
6. Publish packages in dependency order under that authorization. Update the
   Website's Composer lock only after required packages are published, verify
   the real website, and deploy Website from `main` last through its protocol.
7. Check the actual published versions, Composer resolution and public docs
   before reporting the coordinated release complete.

## What the CLI should never do

The CLI should never guess the installed framework version from sibling repositories or from the CLI repo itself.

When it reports the app's Assegai version, it should read that from the target workspace itself, using:

1. the workspace's installed Composer metadata when available
2. the workspace's `composer.lock` as a fallback when installed metadata is not present

That keeps version reporting accurate even when the CLI and the app live in different repositories or different directories.

## Shared release data and enforcement

The membership inventory owns package identities and explicit retired entries.
Each coordinated release needs one reviewed inventory of its agreed line, exact
planned package versions, constraints and Website requirements. CLI owns the
shared reader and validator consumed by:

- the updates advisor page
- release notes scaffolding
- repo health badges
- future compatibility views

Consumers use an explicitly pinned inventory or a validated bundled snapshot;
ordinary commands must not fetch a moving branch or require sibling checkouts.
Generated check receipts bind the inventory digest, exact candidate source and
dependency identities. An editable ready flag or a version label is insufficient.

Preparation checks validate the planned graph and Website candidate before tags
exist. Publication checks separately verify the actual stable package versions,
source identities, Composer resolution and final Website state. Missing evidence
or a changed input invalidates readiness. The validator is read-only and grants
no git, tag, release or deployment authority.

Until those checks are implemented and wired into the authorized publishing
path, the owner-verified inventory and Website readiness check remain mandatory.
Neither this policy nor the membership file alone is an automatic release gate.
