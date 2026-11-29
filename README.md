# atropim-workflow

A small, generic, declarative workflow rule engine for [AtroCore / AtroPIM](https://www.atrocore.com). Rules are `WorkflowRule` records, so no source change is needed to add or alter a process. The module has no knowledge of NPD or any other business domain.

## Requirements

- AtroCore `>=2.3.6`
- PHP `>=8.4`

## Install

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/sthalatech/atropim-workflow" }
    ],
    "require": {
        "sthalatech/atropim-workflow": "^1.0"
    }
}
```

Run `php composer.phar update` from the AtroPIM root as the web-server user, then confirm **Workflow Rules** under Administration → System → Update & Modules.

## Rule model

Each rule targets one entity type and one event (`beforeSave` or `afterSave`).

- `when`: condition that activates the rule
- `guards`: map of error message → condition; a match prevents the save
- `changes`: map of field → value applied before the save

Conditions support `all`, `any`, `not`, and these operators: `equals`, `notEquals`, `in`, `notIn`, `isEmpty`, `isNotEmpty`, `changed`, `transition`. A value beginning with `$` reads another field from the entity.

## Example

Block a Product moving directly from `idea` to `handedOver`:

```json
{
  "when": {
    "field": "npdStage",
    "op": "transition",
    "value": {"from": "idea", "to": "handedOver"}
  },
  "guards": {
    "Complete the earlier NPD stages first.": []
  }
}
```

Set a value when a transition happens:

```json
{
  "when": {
    "field": "npdStage",
    "op": "transition",
    "value": {"from": "launchApproved", "to": "handedOver"}
  },
  "changes": {"npdHandoverDate": "$date"}
}
```

The `$date` example assumes a field named `date`; use any source field available on the entity. Rules can be combined with `all` for compound conditions. Empty objects and empty conditions are treated as `true`.

## Design

- Rules are stored as native `jsonObject` fields; no custom tables or core edits.
- A single entity listener handles all entity types.
- `beforeSave` guards use AtroCore's `BadRequest`, so API and UI saves receive a normal validation error.
- Rules are sorted by `sortOrder`.

## License

GPL-3.0 © Sthala
