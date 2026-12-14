# zenX Print Labels

Buy and print ShipStation API v2 parcel labels from the Zen Cart admin
order-edit page — no need to open ShipStation.

- Package count, weight and dimensions (prefilled from the order)
- Live rate quote, pick a service, confirm the exact cost, then buy
- PDF label opens for printing; stored for reprint
- Tracking number, carrier, service and cost saved on the order panel
- Optional mark-as-shipped with tracking in order history
- Void labels, audit log, admin-profile permissions, idempotency guard
- Demo mode: mock rates and a demo PDF, never calls ShipStation

Requires a ShipStation account with carriers connected and a v2 API key
(shared with zenX Shipping: `MODULE_SHIPPING_SHIPSTATION_RATES_V2_API_KEY`).
Set your ship-from address in Tools > Print Labels before quoting.

Encapsulated plugin, no core edits. Zen Cart 2.2.0–2.2.2.
GPL-2.0. Not affiliated with ShipStation.
