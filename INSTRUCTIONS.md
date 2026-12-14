# zenX Print Labels — Instructions

## Install
1. Copy `JnsPrintLabels` into `zc_plugins/`.
2. Admin > Modules > Plugin Manager > install **zenX Print Labels**.
3. Tools > Print Labels: enter ship-from address, check allowed profiles.
4. Make sure the ShipStation v2 API key is entered in zenX Shipping settings.

## Use
1. Customers > Orders > Edit an order.
2. In the **Print Label** panel, check packages / weight / dimensions.
3. **Get Rates**, pick a service.
4. Confirm the exact cost, tick "Yes, buy this label".
5. **Buy & Print Label** — the PDF opens in a new tab; print it.
6. Tracking is saved on the panel. **Reprint** or **Void** anytime.

## Demo mode
Tools > Print Labels > Demo mode gives mock rates and a demo PDF with
no ShipStation call and no charge. Turn it off for real labels.

## Uninstall
Plugin Manager > uninstall. Label/audit tables are kept.
