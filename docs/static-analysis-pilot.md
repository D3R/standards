# Discovery scope and pilot limitations

GitHub job summaries list up to 50 findings with direct file/line links. The action pins links to the actual checked-out commit; annotation messages also include the source URL because GitHub controls annotation navigation.

The user-facing setup and CI commands are in the [README](../README.md#phpstan-static-analysis-irm-1004-pilot). This document records the coverage boundary, not extra installation steps.

## Ownership and isolation

`bin/d3r-analysis` explicitly avoids the consuming application's Composer loader. Its PHPStan/parser loader belongs to a separate locked public-dependency project in the tool cache. Root project Composer maps and `vendor/d3r.php` are parsed as syntax/data; project PHP is not evaluated. No provider/model is constructed and no configuration, database, queue or external logging is initialized.

The package root adds no PHPStan/parser runtime dependency to a consuming application's dependency graph. The optional command requires PHP 8.2+; updating coding-standard files alone does not run or install PHPStan. Tooling installation is explicit through `setup` or first use of `discover`/`check`. Pinned dependency updates are separate from ordinary project dependency updates.

## What is automatic

- Existing generated provider order, Composer classmap, PSR-4 and legacy PSR-0 source paths.
- Literal `$models`, static properties, parent model-list merges and simple installed-class/interface conditions with bounded source-only interpretation; alias candidates retain their declaring provider. Unrecognised expressions remain gaps.
- Source-proven D3R models registered through literal service bindings as well as model lists. Unavailable service ancestors are recorded separately as unclassified; the scanner does not invent model metadata for them.
- Concrete model/parent graph and breadth-first nested trait XML in FieldBroker structural order. Parent model types receive their own metadata graph, without child-only fields being promoted onto the parent.
- XML fieldset/duplicate precedence and False skip behaviour; lowercase type names are normalised.
- Field-class lookup from the default naming convention and literal binding candidates.
- Known XML properties inside and outside model methods, the inherited model `id` property, and conservative magic-call signatures. No-argument field calls return the default field object; calls with arguments return a precise object only for an exact `return $this` expose contract. Binding overrides, including literal aliases backed by factories, remain mixed because container execution is not inferred. Raw values remain mixed. Native declared properties retain their contracts.
- Existing native method names reserved by token parsing, so XML annotations do not retype them.
- Fresh generation on every check; source hashes include parsed provider/model/trait/field inputs, Composer metadata and absent adjacent XML paths. PHPStan's result cache is retained locally and separated by project root, so projects sharing one tool cache do not replace each other's analysis cache. The generated configuration includes the inventory content hash, so XML/provider/source-only changes invalidate cached results. This deliberately favours correctness over granular cache reuse.

## What remains incomplete

A source model-list declaration is not a complete container execution trace. Factories, arbitrary conditionals, provider boot-time mutations, inherited registration control flow, dynamic alias returns and collection generics are not inferred. No container alias return types are inferred automatically. Explicit project facade/service contracts can be supplied as documented in the README; they are source-validated declarations, not a container execution trace. Trait adaptations affecting the requested metadata methods are reported for review.

In the initial Soho package-command run, 326 model candidates were structurally resolved and 299 generated metadata successfully. Thirty gaps were reported, including provider patterns and implicit XML labels. Subsequent adapter passes resolved the Soho declarations through bounded source rules. The reviewed legacy ModuleFolder implementation is accepted only when its default module paths contain no model files; non-empty module folders remain explicit gaps until instantiability equivalence is tested. Those counts are a snapshot, not a completeness guarantee. A model whose metadata cannot be safely generated is omitted and reported; it is not silently accepted.

Dynamic `getXmlSources()`, including blocks' container-driven sources, requires a shared framework/package rule. Extra XML methods that cannot be resolved cause a coverage gap. Unknown field classes and implicit labels requiring an unreviewed Unicode transliteration remain gaps. ASCII implicit labels follow D3R slugging, and arbitrary well-formed XML container roots are accepted just as FieldBroker accepts them. Projects should not maintain a per-field manifest to work around these patterns; improve the shared discovery rule instead.

The optional finder/collection patch is used only when the installed base-model and collection source hashes match the reviewed d3r/core v5.359.5 sources or an explicitly listed reviewed source revision. It describes `findById()` and `findFirstById()` scalar model-or-false and array collection-or-false results, `findFirst()` / `findFirstBySql()` model-or-false results, and `findBySql()` collection-or-false results. The base collection carries its model type through construction, getCollection, these finders, iteration, toArray, offsetGet, current and firstByField. Item access preserves false where hydration or lookup can fail. The package fixture verifies guarded iteration, offsets, construction, typo rejection, and scalar/array finder distinctions. Other core revisions retain their source contracts until reviewed. The result, discovery report and job summary explicitly distinguish `reviewed-source-pair` from `native-source-fallback`.

The pilot currently has no suppression configuration, baseline, watch mode, full alias return provider, XML relationship/custom collection generics, formatter or linter integration. It does not import an existing project's PHPStan config. A PHPStan class reflection extension supplies known XML properties and variadic magic method presence without replacing existing class PHPDoc or generics. A PHPStan dynamic return extension resolves the field-object result only for inventoried concrete receivers. Native methods retain their existing contracts. Project facade return types use a static-return extension, preserving the helper's original class annotations and generic arguments. SITE_ROOT is represented only for its reviewed source-defined default matching this project; the declaration is scanned, never bootstrapped. Dynamic view, page, session and Config data properties retain their native magic-access behaviour without allowing arbitrary methods.

PHPStan runs with its current directory set to the isolated tooling project and an explicit package-only autoload file. This matters because starting it inside a consumer can automatically load that consumer's Composer files. The integration fixture puts execution sentinels in both model source and `vendor/autoload.php`.

## Verification

Run the standalone source-only integration fixture after setup:

```sh
php tests/static-analysis-metadata.php
php tests/static-analysis-smoke.php /path/to/tool-cache
```

It exercises real PHPStan clean/diagnostic/incomplete-discovery/tooling-failure exits, automatic XML methods, typo detection and a sentinel detecting accidental source execution. Temporary fixture reports are retained outside the project. The earlier external adapter harness also covers XML precedence, XXE rejection, freshness, native-method precedence and restoration. The PHPStan smoke fixture also verifies cached XML renames and restoration; raw values and factory-backed field types stay conservative.

Do not present an advisory CI job, local annotation output, or YAML validation as a successful hosted Actions run. Package push, consumer pin, local installed command execution and hosted CI have separate evidence in the ticket handoff. Before a general release, review residual diagnostics and shared discovery boundaries, validate another real project, prove hosted CI and expand package-owned regression coverage. PHPStan remains the only installed analysis tool in this package workflow.


Reviewed vendor PHPDoc corrections use analysis-only stubs. The toolkit applies them only when the dependency file matches its exact reviewed SHA-256 in `resources/phpstan/framework-contracts.json`; other versions retain native source contracts. Applied patch identifiers are recorded in discovery, inventory and result JSON, and source hashes participate in freshness validation. Examples include array feed sources alongside Countable objects and resolve the Indexable multi-indexer's legacy select parameter in the global namespace. They do not change dependency files or runtime behavior. `php tests/phpdoc-contracts.php <tool-cache>` verifies valid calls, a real invalid argument, native negative controls, source-change fallback, stale metadata rejection and no source execution.
