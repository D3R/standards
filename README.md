D3R Coding Standards
=========

## PHPStan static analysis (IRM-1004 pilot)

This branch adds an optional PHPStan analyser for D3R projects. It discovers model/XML metadata automatically and uses the same commands locally and in GitHub Actions. It does not run the formatter or linter, bootstrap the application, connect to a database, or load the consumer Composer autoloader.

**This is an advisory pilot.** Discovery is incomplete for dynamic provider/model patterns. Reports show those gaps explicitly; exit 2 means tooling failure or incomplete discovery, not a clean analysis. See [coverage and limitations](docs/static-analysis-pilot.md).

### Add it to a project

Until this pilot is released, install its feature branch explicitly:

```sh
composer require --dev "d3r/standards:dev-IRM-1004-phpstan-analysis as 1.4.3"
```

After a release, new projects can use `composer require --dev d3r/standards`; existing projects update to the release containing `bin/d3r-analysis`. Commit the project's Composer manifest and lockfile through its normal review process. Do not install dev dependencies in production just to run analysis.

From the project root:

```sh
vendor/bin/d3r-analysis setup
vendor/bin/d3r-analysis doctor
vendor/bin/d3r-analysis discover
vendor/bin/d3r-analysis check
```

`setup` installs PHPStan 2.3.5 and nikic/php-parser 5.7.0 from the package's tooling lock in an isolated cache with Composer plugins/scripts disabled. `discover` and `check` ensure setup automatically. PHP 8.2+, Composer 2 and HTTPS access to public Composer packages are required. The application's dependency graph is unchanged.

The pilot uses level 5 plus union/nullable receiver checks (`checkUnionTypes`, `checkNullables`, `reportMaybes`). Level 5 alone misses unsafe calls on model-or-false finder results. This is not a count-equivalent configuration to Mago or another project's PHPStan level/baseline. Existing project PHPStan configuration and baselines are not included automatically.

`doctor` checks tool presence; it does not certify discovery completeness. `discover` writes a provenance/coverage report. `check` regenerates metadata and runs PHPStan over the root Composer source paths. No per-field/model manifest or hand-written PHPStan configuration is required. Run a focused check with `--path=src/Products`; repeat `--path` for more roots.

Projects that configure a D3R facade to return an application subclass can declare that contract in `d3r-analysis.json`. The scanner reads JSON as data; it never evaluates `config/app.php`:

```json
{
  "facades": {
    "store": "Project\\StoreHelper",
    "localeMappings": "Project\\LocaleMappings"
  },
  "services": {
    "Store_Basket": "Project\\Basket"
  }
}
```

Only declare types verified against the project's configuration. Each facade must be an existing static D3R method and each class must resolve from source. Optional `services` map literal container aliases to reviewed concrete classes. A service must match its source declaration in provider order; unknown aliases, mismatches and factory-backed declarations fail setup. Nonliteral or undeclared service calls retain their native return type. Provider boot-time changes and conditional registrations still require human review; matching source is validation of a declared contract, not runtime container discovery. Unknown configuration keys (including ignore lists or baselines) fail setup. The configuration and relevant declaration hashes participate in cache validation. These contracts narrow facade return types; they do not add missing methods to the returned class. Source helper generics remain intact. Dynamic view/page/session/configuration data properties are supported separately; unknown page methods still fail.

Existing D3R PHPDocs may use full namespaces without an initial backslash, or unqualified legacy names such as `D3R_Db_Select`. The adapter resolves an existing global class only when normal namespace/import resolution finds none. Explicit aliases and local classes keep precedence; missing types and invalid native calls remain findings.

Optional `parameterTypes` in `d3r-analysis.json` maps `Project\\Mailer::send` to parameter types, for example `{"customer": "Project\\Customer"}`. This lets source PHPDocs retain the native interface while selected methods are analysed against the model their project supplies. Each method and parameter must exist under the project root, the native parameter must be an interface, and the declared class must implement it. Native nullable branches are preserved. These are explicit project assumptions, not inferred interface guarantees. Only the selected parameter's analysis PHPDoc changes; source, native signatures, local annotations and unrelated methods remain untouched. Incompatible callers, invalid arguments and missing methods still produce findings. No project class names are built into the adapter.

Provider signatures and PHPDocs can retain `Interop\Container\ContainerInterface`. For registered container providers, the analyser describes the actual mutable D3R container supplied to `registerServices()`. This contract requires matching fingerprints for the core container factory, provider manager and container-aware trait. It changes only that parameter's PHPDoc in the analysis AST; source files, native signatures, other methods and local variable annotations remain unchanged. Native argument checks and unknown-method errors still apply. A changed implementation falls back to ordinary interface analysis.

Model-family and legacy PHPDoc compatibility declarations belong to the consumer or owning package, rather than this coding-standards package. Optional `stubContracts` names a project-relative JSON manifest mapping independent group names to `sources` (project-relative paths and reviewed SHA-256 hashes) and `stubs` (project-owned `.stub` filenames). Only a group whose complete source set matches is loaded; missing or changed sources retain native analysis and are recorded as contract fallbacks. Unrelated groups remain independent. Optional `modelStub` loads a consumer stub independently of these groups. All manifests, stubs and source inputs participate in freshness checks. Standards ships only common D3R core/finder conventions, with no consumer compatibility catalogue.

A project may set `"modelStub": "phpstan-models.stub"` in `d3r-analysis.json` for its concrete model-family bindings. The file must exist inside the project and end in `.stub`; its hash participates in cache validation. It is loaded independently of compatibility groups and optional packages. Stub declarations supply PHPDocs, while real source continues to determine native signatures, visibility and whether methods exist. Keep these files out of runtime autoloading. Check each declared relationship against the configured model/service bindings when those change.

A project may set `"treatPhpDocTypesAsCertain": false` in `d3r-analysis.json` to preserve defensive checks based on legacy PHPDocs. The default is `true`. This changes PHPDoc certainty for redundant-condition analysis; it retains native signatures, argument validation, union and nullable checks. It does not add an ignore list or baseline.

The reviewed legacy `D3R::page()` contract exposes actual public HTML/REST page methods with their native signatures, without introducing new facade APIs. The controller adapter also accepts the existing untyped `return $this->forward(...)` convention only when returned directly from a D3R action controller. Assignments, native typed returns, other void methods and invalid arguments remain findings.

Generated files default to `.cache/d3r-analysis/`; add that directory to the project's `.gitignore`. Use `--cache-dir=/path/to/cache` and `--report-dir=/path/to/reports` to put all output elsewhere. All options use `--name=value`. `--project=/path/to/project` allows running outside its root.

Exit codes:

| Exit | Meaning |
| --- | --- |
| 0 | No diagnostics and no recorded discovery gaps |
| 1 | Diagnostics, including warnings |
| 2 | Incomplete discovery or a tooling failure; inspect the reports |

Full diagnostics are in `phpstan.json`, coverage/provenance in `discovery.json`, status in `result.json`, and process errors in `phpstan.stderr`. PHPStan's native exit is recorded separately; global/internal analysis errors are tooling failures, while file diagnostics produce exit 1. Exit 0 is limited to the documented static contracts, not proof of full framework coverage.

### GitHub Actions

Keep the normal project dependency-install step, including its approved private registry credentials. Then invoke the package-owned composite action:

```yaml
jobs:
  phpstan:
    runs-on: ubuntu-latest
    continue-on-error: true # Advisory while discovery and diagnostic quality are evaluated
    permissions:
      contents: read
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
          tools: composer:v2.2.28
      # Configure the project's existing private Composer access here.
      - run: composer install --no-interaction --no-progress --prefer-dist
      - uses: ./vendor/d3r/standards/.github/actions/phpstan
```

The action installs isolated tools, performs fresh discovery, runs the same `check` command, emits up to 50 warning annotations, appends a job summary, and explains failures directly in the log and job summary. It shows up to 50 discovery gaps and the top 20 diagnostic categories. It does not upload artifacts or restore/save GitHub caches. Tool files, analysis caches and full JSON reports exist only on the runner for that job. It preserves the failing outcome; the caller's job-level `continue-on-error` makes the pilot advisory. Remove that setting only after discovery gaps and findings have been reviewed. No PR comments, write token, baseline generation, code scanning subscription or `security-events: write` permission is required.

PR commenting is optional and disabled by default. Set `comment-on-pr: 'true'` and grant the calling job `pull-requests: write` to create or update one PHPStan comment with the same bounded summary and a run link, including failures. Comments are skipped for fork pull requests and non-pull-request events. No artifact upload or saved cache is used.

For a custom workflow, the underlying commands are:

```sh
vendor/bin/d3r-analysis setup
vendor/bin/d3r-analysis check --github --report-dir=.github/outputs/phpstan
```

The final failing step prints the specific reason and preserves the original exit code. Do not mask the exit with `|| true`. See [GitHub's workflow command documentation](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-commands) for annotations and summaries.

Installing Standards does not add an analysis job to existing projects; each consumer explicitly selects the action and its analysis configuration.

## Installation
```composer require --dev d3r/standards```

## PHPCS
```
"phpcs_additional_args": {
	"--standard": "vendor/d3r/standards/D3R-PHP.xml"
}
```

or use the stricter standard
```"phpcs_additional_args": {
	"--standard": "vendor/d3r/standards/D3R-DEV-PHP.xml"
}
```

## Dev environment
For your editor I suggest checking this package out globally:

`composer global require d3r/standards`

Then point your editor's phpcs and phpcbf to `/Users/<username>/.composer/vendor/d3r/standards/D3R-PHP.xml`.

## Licence Checker
You will automatically get licence checking in CI if you are using the standard D3R GitHub Workflow.

If you need to add specific packages, vendors or licences to your local project, you can create a `.allowed-licenses.php` config file using the [base config](./.allowed-licenses.php) as a starting point.

As an example, to include an extra vendor and a specific package on top of the base setup, you would add the following to `.allowed-licenses.php`:

```php
<?php

declare(strict_types=1);

use D3R\Standards\ComposerLicenseChecker;

return ComposerLicenseChecker::defaultBuilder()
    ->addAllowedVendor('foo') // Allow all foo packages
    ->addAllowedPackage('printnode/printnode-php') // Specifies MIT in GitHub but not in composer.json
    ->build();
```
