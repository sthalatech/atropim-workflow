---
name: atropim-workflow
description: Move AtroPIM records through stage workflows (such as the NPD product flow) defined with the atropim-workflow module. Use when asked to advance, review, hold, resume, restart or drop a product or other record, to find out why a record cannot move to a stage, or to report where records stand in a workflow.
---

# AtroPIM stage workflows

This skill drives workflows from the [atropim-workflow](https://github.com/sthalatech/atropim-workflow)
module through the [AtroPIM MCP server](https://github.com/sthalatech/atropim-mcpserver).

The MCP server must have the `product-enrichment` (products) or `catalog-management`
(other catalog entities) tool group enabled. With only `catalog-read` you can report
on stages but not move records.

## How the module works

- A workflow tracks one stage field on one entity, e.g. `Product.npdStage`.
- Each allowed move is a transition. AtroPIM shows each as a record action whose
  label names the move ("Shortlist", "Put on hold", "Resume", "Drop").
- A transition can require fields to be filled before it runs, and can set fields
  when it runs (e.g. approved on/by).
- AtroPIM enforces all of this on save. You cannot bypass a gate, and you should
  not try to by editing the stage field directly.

Workflow definitions are admin-only data, so you usually cannot read them. Use the
record's actions and the error messages instead.

## Moving a record

1. Find the record with `search_records` and read its stage field with `get_record`.
2. Call `list_record_actions`. It returns only the transitions valid from the
   current stage, plus any other configured actions.
3. Pick the action whose label matches the request. If none does, the move is not
   allowed from this stage. Say so and list the available actions.
4. Call `run_record_action`.
5. If it fails, the message names the missing fields, e.g.
   `Cannot move to Shortlisted. Fill in the NPD section — Owner.`
   - If the user gave you the values, set them with `update_record` (fields) or
     `set_attribute_values` (attributes), then run the action again.
   - Otherwise report exactly what is missing. Never invent values to pass a gate.
6. Confirm the new stage with `get_record` and give the user the record's `deepLink`.

Ask before running actions that are hard to undo, such as **Drop**, or before
moving many records at once.

## Hold, resume, restart, drop

When a workflow has hold settings:

- **Put on hold** saves the current stage and pauses the record. A reason is usually required.
- **Resume** returns the record to the saved stage. This is the only forward move out of hold.
- **Restart** moves a held or dropped record back to the first stage.
- **Drop** ends the process. A reason is usually required.

## Reporting

To answer "where are things?", search the entity filtered on the stage field and
group the results by stage, e.g.
`search_records {entity: "Product", where: [{"type": "in", "attribute": "npdStage", "value": ["launchApproved", "handedOver"]}], select: ["name", "npdStage", "npdOwnerName"]}`.
Use `describe_entity` to get the stage field's options in order.

## Bundled NPD flow

The module seeds `NPD Product Flow` on `Product.npdStage`:

`idea → shortlisted → inDevelopment → specsFrozen → launchApproved → handedOver → postLaunchReview`,
plus `onHold` and `dropped` from every active stage.

Default gates, which an admin can change:

| Moving to | Requires |
| --- | --- |
| Shortlisted | NPD year, owner, target MRP and cost, year-1 revenue estimate |
| Specs frozen | Final cost, MRP, margin, MOQ, lead time, approval |
| Launch approved | Description, claims, first buy quantity, annual projection, approval |
| Handed over | SKU, barcode, Odoo item created, handover date |
| Post-launch review | Actual sales and margin, returns, decision, reviewer |
| On hold, Dropped | Reason |

Treat the action error messages as the source of truth. The table only helps you
ask for everything up front.
