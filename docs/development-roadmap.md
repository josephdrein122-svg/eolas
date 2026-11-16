# Eòlas development roadmap

The Commercial Rules Engine stage is closed. The application can record commercial rules, simulate them, and store a configuration reference on a new quotation. It does not enforce those rules on a selling journey, and it does not treat a local rule as an insurer or provider decision.

Nothing in the later items below is implemented. Live insurer integrations stay disabled. Aonad and Riviera's existing websites stay unchanged.

## Configuration states

Every later stage must keep these four states separate. A screen, report, snapshot or API response names the state it is using.

| State | Meaning |
| --- | --- |
| Configuration recorded | The rule is stored with its owner, authority, evidence, dates and audit trail. It does not change a quotation, a journey or an external system. |
| Configuration simulated | The resolver has shown what the rule would do, with the reason, version and resolved value. The stored premium is unchanged and no insurer has been contacted. |
| Configuration enforced locally | Eòlas applies the resolved rule on the server for a Riviera-authorised setting. A public page, an agent page and a direct API request all receive the same decision. This is still an Eòlas decision, not an insurer decision. |
| Configuration confirmed by an external provider | NVT, Open GI, or the insurer has returned or accepted the value. Only this state is the provider's premium, eligibility or policy result. |

An insurer-owned rule can be recorded and simulated. It becomes enforced locally only after the insurer authority and the required approvals exist. It becomes provider-confirmed only when that provider has actually returned or accepted it.

## Closed: Commercial Rules Engine

Managers can draft, validate, approve and publish local fees, Riviera discounts, postcode rules, channel restrictions and product availability. Insurer-funded discounts and insurer risk rules stay recorded. The preview uses the same resolver that stamps a configuration version onto a new quotation. Publication does not change an NVT premium, an Open GI value, or an issued policy. The person who drafts a material change cannot approve or publish it. Postcode and insurer-risk changes need compliance approval.

## Later work

These items are not started. They depend on the closed rules engine and on one another as stated below. Live selling stays off until the enforcement item is accepted.

### 1. Enforce local rules on every quotation path

Published product availability, insurer suspension, postcode rules and channel restrictions are applied on the server before a price is offered or a sale continues. The public journey, the agent journey and a direct API request all use that check. Hiding a button is not sufficient.

Insurer-owned rules stay subject to their own authority. A Riviera manager cannot enforce an insurer underwriting rule, and a local suspension is not described as a change inside NVT.

**Depends on:** the closed rules engine and its approval records. The immutable snapshot in item 2 is required in the same release, so enforcement does not rewrite a quotation that was priced earlier. This item is required before any live selling is enabled.

**Accepted when:**

- A suspended insurer, an unavailable product, an excluded or referred postcode, and a restricted channel produce the same decision on the public journey, the agent journey and a direct API request.
- The decision is made on the server and names the rule version that caused it.
- An insurer-owned rule is not enforced unless its insurer authority and approvals are recorded.
- Existing policies stay in force, and an insurer premium already returned is not overwritten.
- Automated tests cover all three entry points, including a request that does not use the staff interface.

### 2. Keep an immutable configuration snapshot on each quotation

Each quotation keeps the configuration that applied when it was priced. That record includes the applicable fee, discount, eligibility and insurer-availability rules, their version identifiers, and the resolved values. Later changes to published settings do not reprice that quotation.

**Depends on:** the configuration version already stored on a new quotation. Item 1 must write this snapshot at the moment of enforcement. Item 4 must read it rather than the current published rules.

**Accepted when:**

- The snapshot contains each applicable rule, its version, its resolved value, and whether that value was recorded, simulated, enforced locally, or confirmed by an external provider.
- Changing, replacing or expiring a rule leaves the stored snapshot and the stored premium as they were.
- An explicit new quote or re-quote creates a new snapshot. It does not alter the earlier one.
- Historical quotations that predate the snapshot remain unchanged and are identifiable as having no snapshot.

### 3. Show insurer instructions and special terms in context

Agents see the relevant insurer instruction or special term while quoting, referring, renewing and servicing a policy. Where the instruction requires acknowledgement, the agent acknowledges it there. The acknowledgement is stored once.

**Depends on:** the closed instruction and agreement register, including pinned notices and acknowledgement. It does not depend on enforcement or on an external provider.

**Accepted when:**

- A current instruction or term appears on the quotation, referral, renewal and policy-servicing screens when its product, insurer, scheme, channel, transaction and dates match.
- A superseded or out-of-date instruction remains in history and is not presented as current.
- Acknowledgement is offered only when the instruction requires it, and a second acknowledgement does not create a second record.
- Showing or acknowledging the text does not change the insurer price.

### 4. Report the commercial result of a published change

The Manager Command Centre shows what a published change did: discount utilisation, conversion, written premium, broker revenue, and any other performance movement that can be measured from stored records.

**Depends on:** item 2, so each result is tied to the configuration version that was in force. Utilisation counts only rules that were enforced locally or confirmed by a provider. Simulated rules are labelled as simulated and are not counted as sales.

**Accepted when:**

- A published fee, discount or restriction can be opened from the Command Centre and shows utilisation, conversion, written premium and broker revenue for a chosen period, with the previous period beside it.
- Written premium comes from policies, not from quotations. Broker revenue comes from stored commission or fee transactions.
- A period with no matching records says so. No figure is estimated, and a stored total is labelled as a stored total rather than a reconciled insurer bordereau.
- The report does not change a quotation, a policy or an external system.

### 5. Let Eòlas Intelligence analyse, draft and track outcomes

Eòlas Intelligence can read published changes and their measured results, recommend an improvement, prepare a draft proposal, and track what happened after a change. It cannot publish a commercial or underwriting change.

**Depends on:** item 4 for measured outcomes, item 2 for the configuration each quotation used, and the closed approval workflow. A draft created by Intelligence uses that same workflow.

**Accepted when:**

- Intelligence can list a published change, the snapshot versions it affected, and the measured result from item 4.
- A recommendation is saved as a draft. It names the rule it would change and the reason.
- Publishing that draft still requires a different authorised person, and compliance approval where the rule type already requires it.
- Intelligence cannot change an insurer premium, an underwriting rule, product eligibility, or an issued policy.

## All Sport Insurance and underwriting intelligence

The demonstration broker stored as brand code `HBR` is All Sport Insurance. The code and the existing record identifiers stay in place. Riviera Insurance is unchanged. Official All Sport FCA, address, telephone, email and logo details have not been supplied, so the old demonstration contact fields are not treated as official.

### Phase A — in place

All Sport can prepare a Private Car quotation in the agent workspace. The risk uses the shared motor fields with a Private Car question set. Taxi keeps its own questions and the NVT product `TX`. Private Car is not sent through that product. No insurer API is called. The stored quotation total is not an insurer price.

### Phase B — underwriter workflow in place

Managers record underwriter organisations, contacts, and a separate appetite for each product. Agents prepare a Private Car draft for each selected underwriter, record a manual send date, store each reply without overwriting an earlier one, and compare those stored terms. The insurer price and the broker fee stay separate. A customer summary is written by the agent; the lowest price is not selected automatically. Follow-ups become tasks, outstanding replies appear on the agent dashboard, and overdue replies appear in the Manager Command Centre. Stored responses can be counted later. No underwriter is ranked, no mailbox is connected, and no email is sent.

### Phase C — manual email review in place

A reviewer can import one selected message, or a sanitised sample set, for the broker they are working in. Messages are classified and fields are extracted with local rules. The same message is not imported twice. A person can correct a field, confirm a quotation, resolve an underwriter, reject an unrelated message, or verify an extraction. Only a verified reply is stored in the historical market record, and a revised premium is kept beside the original. Conflicting amounts and amounts mentioned in passing stay out of the premium figures until a reviewer resolves them. Instructions inside a message are stored as text and are not followed. Microsoft 365 and Gmail are present as adapters and are not connected. No mailbox credentials are stored, no folder is scanned, and no external AI service is called.

### Phase 4A and 4B — intelligence foundation in place

Local development may call the model for a synthetic connection check, a demonstration-record sales draft, or aggregate counts. Customer names, contact details, addresses and real quotation files are not an approved category. An administrator can stop requests for the current broker. If the model is unavailable, or it mentions a figure that is not stored, the Sales Coach shows the stored record instead and withholds the draft.

Call assistance is not built. A future speech service would need an authorised telephony provider that can supply both sides of a call, a recorded consent or other lawful basis, a retention and deletion period, and an agent action before any audio is captured. A browser microphone cannot be assumed to hear a telephone call. Typed objections stay independent of that work.

The provider key stays in the local environment only. AI configuration shows the provider, model, usage estimate, and whether a key, approval, and data categories exist. It does not show the key. A synthetic connection check is available once those three are recorded. The typed sales coach is on the dashboard, customer, quotation, policy, and Intelligence pages. On a demonstration record, or when no record is attached, it may ask the model to draft a short reply from the stored figures. A real quotation is not sent. If the model is off, it reads the stored premium, fee, underwriter replies, and published fee or discount rules and does not invent a discount. It does not record a call.

Eòlas Intelligence shows stored counts, a rule-based daily plan, and verified underwriter replies for the selected broker. Ask Eòlas may explain those counts. It does not receive a customer record and it still refuses to issue, price, pay, cancel, or send. Underwriter averages and business-development tables stay calculated in Eòlas. A written model explanation of those tables is not approved. A reviewer can record a retention period and upload selected .eml, .mbox, and .zip files. Those files are queued and then classified with the same local rules as a pasted message. Outlook .msg files are counted and not parsed. A ZIP entry with an unsafe path is rejected. Demonstration and sample replies stay out of the statistics. A historical average is shown only when at least five comparable verified quotations exist, and it is labelled as history rather than a current quotation. No mailbox is connected.

The older Open GI samples are historical technical notes only. They are not a Private Car or Home quotation API, and they are not connected. Taxi NVT mapping is unchanged.

### Phase 5A and 5B — Got 2 Insure online Private Car, in place without rating

Got 2 Insure is a separate broker, brand code `G2I`, quotation prefix `G2I`. Official FCA and contact details have not been supplied. Its Private Car product is the online Quote & Buy journey at `/quote/got-2-insure`. It uses the same motor questions as All Sport and writes the same `motor_risk` record. All Sport keeps the underwriter submission workspace. Got 2 Insure does not. An agent can save a new quote version from a draft or referred Private Car quotation; the earlier version and any underwriter replies stay on the quotation. Journey events are stored on the existing activity record. Open GI HostedQuotes is not called. No premium is calculated.

### Phase 5D — Internal New Quote, in place without live rating

An agent can start a quotation from the staff application without a public journey. The product list is limited to the selected broker. Taxi and Private Car reuse their stored questions. Home shows only the field names already stored on the product. Other products can be opened, but no questions are invented for them. Drafts can be saved and reopened. A new version keeps earlier insurer results on the previous version. Insurer results can be stored as labelled test fixtures, including a quote, a referral, a decline with and without a reason, a technical error, a timeout, and a result that was not attempted. No NVT or Open GI request is sent. Taxi product TX is unchanged. Private Car still has no confirmed product code.

### Phase 5E — One quotation engine, Taxi rating gated

Public Quote & Buy, an agent-started quotation, and a Got 2 Insure re-quote now use the same Taxi and Private Car questions, risk record, versions, and insurer-result storage. Got 2 Insure online quotations open in the internal workspace. All Sport keeps the underwriter panel. The public Taxi desk is unchanged. A full Taxi request no longer invents a licence number, title, excess, residency date, occupation code, employment code, legal type, daytime location, or owner. Get Insurer Quotes uses the existing NVT client and product TX. It does not send unless `NVT_QUOTE_AUTHORISED` is true and the required answers are present. Every returned insurer stays on that version. A timeout, a connection failure, and a validation failure stay separate from an insurer decline. Fixtures and mocks cannot be bought and are excluded from insurer performance. Private Car NVT and Open GI Home remain unable to send.

### Phase 5C — Agent queue, continuation, and version history

Got 2 Insure staff see an intervention queue for referred, incomplete, waiting, and abandoned online Private Car quotations. An agent can issue a new customer continuation link. Only the hash is stored, and the previous link stops working. The re-quote screen compares the original version with the latest revision and saves the correction as the next version. Private Car NVT stays unable to send: there is still no confirmed product code, and Taxi product TX is unchanged. The inner HostedQuotes request and risk documents are still not in the available code or notes.

### Not started

These depend on a further approved data category or a larger verified book. None of them sends a customer record or changes a price.

- Real quotation coaching and operational briefings. An objection is classified locally into a specific category, and the customer's words are not sent. Settings shows the exact fields for the selected broker, the prepared fictional quotation to try first, and the information that is never included. An administrator approves one category for that broker and can withdraw it immediately. The emergency stop blocks every request even if a category remains approved. Neither category is approved until that control is used. Helpful and not-helpful feedback is stored for the broker, product, objection category and model. It does not change a prompt. A morning briefing, an underwriter explanation and a business-development narrative use those same packets and are not scheduled.
- Model explanations of underwriter history and business development. The stored counts are visible. A cause is not inferred.
- Predictive renewal or conversion scores.
- Scheduled intelligence jobs.
- Phase D ranking beyond the five-reply historical threshold already shown.
- Phase E. A confirmed Private Car API or an authorised market comparison. Manual indications stay separate from underwriter offers. Comparison websites are not scraped.
- Phase G. Optional call transcription, only after telephony audio, privacy and provider access are confirmed.
- Phase H. Command Centre measures that treat assistant use as the cause of a sale.
