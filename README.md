# OpenAPI generator for Laravel — architecture showcase

A code-first OpenAPI 3 generator built on top of [Scribe](https://scribe.knuckles.wtf/).
It derives a complete, reference-deduplicated OpenAPI document directly from Laravel
**FormRequests**, **API Resources**, **enums** and **custom validation rules** — so the
spec is always in sync with the code that actually validates and serialises the payloads,
with no hand-written YAML.

> This is a **read-only showcase** extracted from a private project to demonstrate the
> design. It is not a standalone runnable package — it references a handful of host-app
> contracts (see *Integration points* below).

## What it solves

Scribe extracts docs from code but stops at a fairly flat representation. This layer adds:

- **Typed request schemas from validation rules** — a FormRequest's `rules()` become a
  proper JSON Schema (types, enums, nested objects, arrays-of), including custom rule
  objects that describe themselves.
- **Response schemas from API Resources** — `JsonResource::toArray()` output is turned
  into schemas, with pagination envelopes handled.
- **Reference deduplication** — repeated shapes are hoisted into `components/schemas` and
  referenced via `$ref` instead of being inlined everywhere.
- **Spec validation** — the generated document is parsed back and validated so a broken
  build fails loudly.

## Architecture

Two cooperating stages: **strategies** feed Scribe's extraction, then a **pipeline** turns
each extracted route into a fully-typed OpenAPI path item, while **builders** produce the
schemas both sides share.

```
FormRequest / Resource / Rule / Enum
        │
        ▼
┌─────────────────────────────┐
│ Strategies                  │  Scribe extraction hooks
│  · GetFromCustomValidation… │  pull params from validation rules,
│  · …WithEnumExample         │  enums and seeded examples
│  · GetFromNestedRequest     │
└──────────────┬──────────────┘
               ▼
┌─────────────────────────────┐        ┌──────────────────────────┐
│ PathItemPipeline            │        │ Builders (SchemaBuilder) │
│  each pipe adds one facet:  │◀──────▶│  · RequestSchemaBuilder  │
│  · RequestBodyPipe          │ shared │  · ResourceSchemaBuilder │
│  · QueryParameterPipe       │ schema │  · EnumSchemaBuilder     │
│  · DataResponsePipe         │ svc    │  · DocumentableRule…     │
│  · ErrorResponsePipe        │        │  · PHPStanTypeResolver   │
│  · ValidationMessagesPipe   │        └──────────────────────────┘
│  · RouteModelBindingPipe    │
│  · MiddlewareAbortsPipe     │                    │
│  · ToArrayResponsePipe …    │                    ▼
└──────────────┬──────────────┘        ┌──────────────────────────┐
               ▼                        │ SchemaService +          │
        OpenAPI PathItem                │ ClassMapRegistry +       │
               │                        │ SchemaRefGenerator       │
               └───────────────────────▶│  dedupe → components/$ref│
                                        └──────────────────────────┘
                                                    │
                                                    ▼
                                     ValidateOpenApiCommand (cebe/openapi)
```

### Key pieces

- **`OpenApi/Builders/`** — the `SchemaBuilder` contract and implementations. Each knows how
  to turn one source (request, resource, enum, custom rule) into a JSON Schema fragment.
  `PHPStanTypeResolver` reads PHPStan-level type information to resolve property types that
  aren't visible from reflection alone.
- **`OpenApi/PathItemPipes/`** — a pipeline where every pipe enriches one aspect of a path
  item (body, query, responses, validation messages, route-model binding, middleware-driven
  aborts). Adding a new documentation facet = adding one pipe.
- **`OpenApi/SchemaService` + `ClassMapRegistry` + `SchemaRefGenerator`** — registry of
  emitted schemas, stable `$ref` naming and deduplication into `components/schemas`.
- **`Strategies/`** — Scribe extraction strategies that understand custom validation rules,
  enum examples and seeded example data.
- **`Attributes/`** — `#[ResponseField]` and reusable common responses (server error,
  validation error) declared as PHP attributes.
- **`Commands/ValidateOpenApiCommand`** — parses and validates the final document via
  `cebe/openapi`.
- **`ScribeServiceProvider`** — wires strategies, pipes and builders into Scribe.

## Design notes

- **Single source of truth.** The spec is generated from the same rules/resources the app
  runs on — docs can't drift from behaviour.
- **Open for extension.** New response types or parameter sources are new *pipes* or
  *builders*, not edits to a monolith — the pipeline and the `SchemaBuilder` contract keep
  each concern isolated.
- **Fail-closed.** A generated spec that doesn't validate breaks the build.

## Integration points (host-app contracts)

To keep the showcase focused, these host-app types are referenced but not included:

- `App\Rules\Contracts\DocumentableRule`, `App\Rules\{NestedRequest, ArrayOf, Enum}` —
  custom validation rules that describe their own schema.
- `App\Http\Requests\Contracts\HasValidationRules`, `App\Http\Requests\PaginatedRequest`,
  `App\Http\Resources\PaginationMeta` — request/response conventions.
- `App\Support\TestData\SeededExamples` — example data source.

## Stack

PHP 8 · Laravel · [Scribe](https://scribe.knuckles.wtf/) · [cebe/php-openapi](https://github.com/cebe/php-openapi) · PHPStan
