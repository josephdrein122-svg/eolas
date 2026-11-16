# Ionad Car Autofill Assistant v1.1

## New workflow
1. Set the installed Eòlas address in `config.js` before loading the extension. Local development uses `http://127.0.0.1:8100`. A deployed installation uses its HTTPS Eòlas origin. Reload the unpacked extension after changing it.
2. Load the Chrome extension via `chrome://extensions` > Developer mode > Load unpacked.
3. Log in to Eòlas as an authorised staff member and open the Private Car quotation. Click **Click to copy Ionad code**. That creates a separate short-lived code. It is not the quotation reference.
4. Paste the code and click **Retrieve quotation** once. The agent does not enter an Eòlas address. The code works once. A developer address override is available only inside Developer settings.
5. The reference and mapped quote answers are retained in `chrome.storage.session` across quotation pages. On each page, click **Fill current page**, review answers, and manually click Next.
6. Use **Clear current quote** to remove the cached quote immediately.

## JSON fallback
Expand **Alternative: paste or upload JSON**, paste the JSON and click **Use pasted JSON**, or upload a JSON file. **Copy template** provides a blank example. The same Fill current page button then works across multiple pages.

## Eòlas API contract (NOT implemented by this extension)
A successful authenticated response should be JSON, either flat Ionad-format answers or grouped information. A grouped example:
```json
{
 "success": true,
 "quoteReference": "ABC1234324",
 "vehicle": {"registration":"AB12 CDE","purchaseMonth":"05","purchaseYear":"2024","annualMileage":8000,"usage":"Social and commuting","nightParking":"Drive"},
 "proposer": {"title":"Mr","firstName":"Example","surname":"Driver","dateOfBirth":"1985-06-14","maritalStatus":"Single","address":{"line1":"1 Example Road","line4":"Exampletown","postcode":"AA1 1AA"}},
 "driving": {"licenceType":"Full","claims":[],"convictions":[]}
}
```
The example is not real personal information. Existing flat data and grouped data can both be used. The endpoint must deliver correct option labels/values for any nontrivial mappings. Missing values remain missing. The quote reference is not an authentication secret.

The extension posts the one-time code to `/api/integrations/ionad/redeem` with `credentials: 'omit'`. That code is the credential. The extension does not store a staff password or a permanent API key.

## Security and usage
- No auto-submit, navigation, CAPTCHA bypass or price scraping.
- Quote data is kept in `chrome.storage.session`, cleared with Clear current quote, and normally goes away when the browser session ends. API base URL only (no secrets) is saved in `chrome.storage.local`.
- Only authorised agents should retrieve quote information. Audit requests server-side; scope access by agent permissions. Do not put tokens or personal information into URL query strings.
- The Chrome extension is not evidence that CTM or another destination permits pre-filling: check terms / get approval before using it there.
- Fields such as autocomplete occupation, licence details and conditional claims may require manual handling.
