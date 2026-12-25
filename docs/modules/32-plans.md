# 32 — Plans

T-277, asked by Akash on 25 Dec 2026: paid plans, some features only in paid plans, bought on the web only and later. Names like Premium and Elite, and a plan for group admins, are his too. **The mobile app must look as if there were no plans at all.**

## Plans to start with

| | Basic (`free`) | Premium | Elite | Ultimate | Partner, for a group admin |
|---|---|---|---|---|---|
| Price a year | – | ₹1,499 | ₹2,999 | ₹4,999 | ₹14,999 |
| Subscribers they manage | – | – | – | – | 25 |
| Companies | 1 | 2 | 5 | no limit | 5 for each subscriber |
| Users, with the owner | 1 | 3 | 10 | no limit | 10 for each subscriber |
| E-way bills, GST number lookup, purchase from PDF, XML import and export | – | ✓ | ✓ | ✓ | ✓ |
| E-invoices, GSTR-2A / 2B matching, Meesho and Flipkart import | – | – | ✓ | ✓ | ✓ |
| Tally sync | – | – | – | ✓ | – |

Everything else is in every plan. `PlansSeeder` runs on every deploy but only adds a missing plan; the main admin edits prices, limits and features under admin → Plans.

**Current subscribers** (Akash, 25 Dec): limited too. The old Free plan became Basic (`free`), and everyone who was on it is on Basic until the main admin gives them another plan.

## Group admin plans

- `plans.audience` = `group_admin`; the plan is on the group admin (`users.admin_plan_id`), and `limits.max_subscribers` says how many subscribers they may have. Limits and features apply to each subscriber.
- A subscriber the group admin adds gets the group admin's plan. A new plan of the group admin moves the subscribers that share the old one.
- A subscriber moved to a group admin gets that plan only from Basic or from another group plan; a plan of its own stays. One that leaves the group goes to Basic.
- A group admin from before the plans has none: no limit on subscribers, who are on Basic. Giving them Partner moves those Basic subscribers to it.

## Rules

- `plans.limits` = `{max_companies, max_users, max_subscribers, features}`. A limit of null = no limit. `features` holds keys of `App\Domain\Saas\Features::ALL`; `["*"]` = all, also later ones.
- `PlanGate` answers everything. A feature that is not in `Features::ALL` is in every plan.
- Tally sync needs the plan **and** the admin's switch per subscriber (module 24), as long as it is being tried out. The GST lookup switches also stay.
- A smaller plan deletes nothing: companies and users above the limit stay and work, only new ones are refused. Pages of missing features leave the menu. Without Tally sync the connection is ended as with "Disconnect": bills from Tally can be changed here again, and connecting the same company later continues.
- Only the main (super) admin changes a subscriber's plan: Subscribers → Change plan, any active plan, Partner included. The old `subscriptions` row is ended, a new one starts, and it is in the audit log.
- There is no payment, trial or end date yet (T-200).

## Where it is enforced

| Place | How |
|---|---|
| Web pages | `LimitedPage::planFeature()` |
| Reports, web and API | `Access::report()`, `Features::report()` |
| API | `EnsureRole` with `Features::ofRequest()` |
| Companies, users | `CompanyActions`, `RestoreActions`, `TeamActions` |

**New paid feature:** add it to `Features::ALL`, then to its page (`planFeature`), its route or report in `Features`, and the app's `routeFeatures`. Tick it in the plans; only plans with every feature get it by themselves.

## Web

Tools & utilities → **Plans**, for the owner: what each plan has and which one they are on. Changing goes through the support email until online payment exists.

## Mobile app: never mention plans

- The user object has no plan. `unavailable` lists what the app leaves out, without a reason: feature keys, `portal_logins`, `create_company` and `add_user` once the limit is reached, `team` when the owner can't have users, `add_subscriber` for a group admin who is full.
- A refused call answers `NOT_AVAILABLE`, "This isn't available for your account." Never send plan names, prices or "upgrade" to the app. `PlansTest` checks this, and a test in the app repository looks for such words in its code.

## Open: Apple

App Store rule 3.1.3(b) lets an app open features bought on a website only if they are also sold inside the app. Hiding all mention of plans may not be enough. To be settled before online payment starts.

## Tests

`tests/Feature/Api/PlansTest.php`.
