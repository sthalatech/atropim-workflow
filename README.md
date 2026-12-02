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

Run `php composer.phar update` from the AtroPIM root as the web-server user. On first install the module runs all its migrations once (`Workflow\Event::afterInstall`), which seeds the bundled NPD flow; on later updates core runs only the new migrations. Administration → Tools has four entries: Workflow Definitions, Workflow Stages, Workflow Transitions, and Transition Rules.

Each active transition is exposed as a native record-action button whose visibility is conditional on the record's current stage. Set `Workflow Transition → Button Label` to customize it; the migration supplies sensible NPD labels. Saving a Workflow, Stage, Transition, or Transition Rule automatically resynchronizes its generated buttons. Generated actions are reserved: they cannot be created or edited as ordinary Action records. If one is deleted, the next workflow-definition save regenerates it. Disabling or deleting a workflow deactivates its buttons; cached stale buttons are also rejected at execution time. Clicking a button updates the stage through the standard record service, so workflow guards and AtroPIM field validation still run and their errors are displayed normally.

## Model

- **Workflow**: target `entityType`, `stageField`, active flag, sort order, and optional hold settings:
  - `resumeStageField`: field that stores the stage a record was in before it was put on hold.
  - `holdStage`: stage code meaning "paused". Entering it saves the previous stage; leaving it is only allowed back to that saved stage (the **Resume** button), to `restartStage`, or to `dropStage`.
  - `restartStage` / `dropStage`: stage codes a held record may restart at or be dropped to.
  Leave `holdStage` empty for a workflow without hold/resume; the engine has no built-in stage codes.
- **Workflow Stage**: `code` must equal the value stored by the target stage field.
- **Workflow Transition**: explicit `fromStage → toStage` and optional `buttonLabel`; any unlisted change is rejected before save.
- **Transition Rule**: `requireFields` (list of field names + error message) or `setFields` (field → value map).

Transitions without a Button Label get a generic label from the stage names and hold settings ("Move to Shortlisted", "Put on hold", "Resume", "Drop", "Restart at Idea", "Complete Post-launch review" for a same-stage transition). Rule values `$now` and `$user` set the current time and user. Other rule values beginning with `$` copy another field. Use `$@field` for the previous persisted value. Rules execute in `sortOrder`. The listener uses the target entity's previous persisted stage, so a stage change and its gate payload are evaluated consistently in one save.

## Bundled NPD flow

Migration `V1.1.0` seeds `NPD Product Flow` for `Product.npdStage`:

`idea → shortlisted → inDevelopment → specsFrozen → launchApproved → handedOver → postLaunchReview`

It also seeds `onHold` and `dropped` paths from every active stage, each requiring `npdReason`. Stage gates follow the source document:

- Shortlisted: NPD year, owner, target MRP/cost, Year-1 revenue estimate.
- Specs frozen: final cost, MRP, margin, MOQ, lead time, approval.
- Launch approved: description, claims, first buy quantity, annual projection, approval.
- Handed over: SKU, barcode, Odoo item created, handover date.
- Post-launch review: actual sales/margin, returns, decision, reviewer.
- On hold / Dropped: reason.

Category specifications, pre-launch testing records, documents and saved views remain separate phase-1 configuration as described in [atropim-catalog](https://github.com/sthalatech/atropim-catalog) (`docs/npd.md`), which defines the NPD fields. The NPD flow's hold settings (V1.1.21) are `holdStage = onHold`, `restartStage = idea`, `dropStage = dropped`, `resumeStageField = npdStageBeforeHold`. A product moved to On hold records its previous stage in `npdStageBeforeHold`; the **Resume** button (V1.1.20) moves it back to that stage. `On hold → Idea` and `Dropped → Idea` are also allowed to restart the NPD process. The seed is data and can be edited in the UI. Upgrade migration V1.1.3 replaces only the original seeded definition; user-created workflows are untouched.

## AI agents

Agents can run transitions through the [AtroPIM MCP server](https://github.com/sthalatech/atropim-mcpserver):
its `list_record_actions` and `run_record_action` tools expose the same buttons, with the same guards.
[`skills/atropim-workflow/SKILL.md`](skills/atropim-workflow/SKILL.md) is an [Agent Skill](https://agentskills.io)
that teaches an agent the process: pick the transition, fill gate fields from the error message, hold and resume.
For clients without skill support, paste its body into the agent's instructions.

## Design

- Four native entities, one native action type, and one transition endpoint; no core overrides and no NPD logic in PHP.
- One `beforeSave` listener builds the active workflow definition once per entity type/request.
- Undefined transitions are rejected atomically with a normal `BadRequest` validation error.
- Only administrators should have access to workflow definition entities.

## License

GPL-3.0 © Sthala

Records with an empty stage are outside the workflow (opt-in). Missing-field errors name the form section and attribute group where each field is. Same-stage transitions (Complete review) run their `setFields` rules; values `$now` and `$user` stamp the time and the acting user (V1.1.20 records Review Completed On/By). Migration V1.1.7 rebuilds the NPD Product Flow using the source-document gates. Tag v1.1.9 publishes that correction. Migration V1.1.11 seeds native transition buttons for that flow.
