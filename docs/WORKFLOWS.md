# Order and offer workflow

## Order states

- `open`: accepting offers
- `assigned`: an offer was accepted and a project was created
- `in_progress`: work has started
- `delivered`: an editor submitted a delivery
- `completed`: the employer confirmed completion
- `cancelled`, `archived`, `disputed`: controlled terminal or review states

## Offer states

- `pending`
- `accepted`
- `rejected`
- `withdrawn`

An editor can submit one offer per order. A submission is accepted only while the order is open and at least one of the editor's active professions matches the order professions.

## Atomic acceptance

The acceptance service starts a transaction and locks the order/offer rows with `SELECT ... FOR UPDATE`. It rechecks ownership, order state and offer state inside the transaction. It then:
1. Marks the selected offer accepted.
2. Rejects the other pending offers for that order.
3. Moves the order to assigned.
4. Creates the project and project event.
5. Creates the project conversation and its two participants.
6. Creates a notification for the editor.
7. Commits once.

The unique constraint on `projects.order_id` is an additional database-level guard against multiple projects for one order. If any step fails, the transaction rolls back.

## Known scope boundary

Project progress, cancellation/dispute handling, delivery upload, payment checks and chat message APIs are not implemented yet. They must use the same ownership checks and transactional state transitions rather than changing status directly from the browser.
