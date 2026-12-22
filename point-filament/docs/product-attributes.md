# Product attributes

Master Control → tenant Settings → POS → Default product attributes lets an administrator list attribute names, such as Color and Size, for that tenant. Save POS to apply the changes.

New products start with those names and blank values. Users can change or remove the suggested rows and add other attributes. Changes to the defaults do not alter existing products or other tenants.

In the current Inventory Report, the Product filter lists each product name once. Selecting a name groups its products by the first default attribute and shows each product's barcode, remaining attributes and stock separately. Selecting All products shows every product name with its variants grouped by that attribute. Exports retain all attributes. If no default attributes are configured, All products groups by product name and shows all saved attributes; selecting a single name shows its variants without attribute groups. Missing attribute values are shown as not specified. The report's other filters, including branch, continue to apply. Historical snapshots do not contain historical attribute values, so this view is only available for current inventory.

Deployments must run `php artisan migrate --force` to add the tenant setting.
