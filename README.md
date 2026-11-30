# atropim-workflow

A small state-machine workflow module for AtroCore / AtroPIM. Workflows are data records, not PHP code: define a Workflow, its Stages, allowed Transitions, and Rules attached to each Transition.

## Requirements

- AtroCore `>=2.3.6`
- PHP `>=8.4`

## Install

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/sthalatech/atropim-workflow" }
    ],
    "require": { "sthalatech/atropim-workflow": "^1.1" }
}
```

Run `php composer.phar update` from the AtroPIM root as the web-server user. Administration → Tools has four entries: Workflow Definitions, Workflow Stages, Workflow Transitions, and Transition Rules.

## Model

- **Workflow**: target `entityType`, `stageField`, active flag, sort order.
- **Workflow Stage**: `code` must equal the value stored by the target stage field.
- **Workflow Transition**: explicit `fromStage → toStage`; any unlisted change is rejected before save.
- **Transition Rule**: `requireFields` (list of field names + error message) or `setFields` (field → value map).

Rule values beginning with `$` copy another field. Use `$@field` for the previous persisted value. Rules execute in `sortOrder`. The listener uses the target entity's previous persisted stage, so a stage change and its gate payload are evaluated consistently in one save.

## Bundled NPD flow

Migration `V1.1.0` seeds `NPD Product Flow` for `Product.npdStage`:

`idea → shortlisted → inDevelopment → specsFrozen → launchApproved → handedOver → postLaunchReview`

It also seeds on-hold and dropped paths. Gates require the business case, commercial specs, launch details, handover fields, and review decision at their respective transitions. The seed is data and can be edited in the UI.

## Design

- Four native entities; no core overrides and no NPD logic in PHP.
- One `beforeSave` listener builds the active workflow definition once per entity type/request.
- Undefined transitions are rejected atomically with a normal `BadRequest` validation error.
- Only administrators should have access to workflow definition entities.

## License

GPL-3.0 © Sthala
