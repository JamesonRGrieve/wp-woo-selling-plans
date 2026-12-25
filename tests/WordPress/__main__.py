# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""A subscription from the product page to its renewals, on a real WordPress and WooCommerce.

python3 -I tests/WordPress <site url>, with WP set to the wp command.
"""

import json
import re
import secrets
import sys

from shop import Shop, Visitor, at, together

SETUP = r"""
use WooSellingPlans\Interval;
use WooSellingPlans\Plan;
use WooSellingPlans\Wp\Plans;
$make = static function (string $name, string $price): int {
    $product = new WC_Product_Simple();
    $product->set_name($name);
    $product->set_regular_price($price);
    return $product->save();
};
$coffee = $make('Coffee', '20');
$club = $make('Club box', '30');
$product = wc_get_product($club);
Plans::applyOnly($product, true);
$product->save();
$monthly = Plans::save(new Plan('Monthly', Interval::Month, discount: 10.0, productIds: [$coffee, $club]));
$weekly = Plans::save(new Plan('Weekly', Interval::Week, productIds: [$coffee]));
$buyer = wc_create_new_customer('sam@example.com', 'sam', wp_generate_password());
echo wp_json_encode(['coffee' => $coffee, 'club' => $club, 'monthly' => $monthly, 'weekly' => $weekly,
    'buyer' => $buyer]);
"""
PLAN = ("Coffee", 1, 1800)
CONTRACTS = "WooSellingPlans\\Wp\\Contracts"
RENEWALS = "WooSellingPlans\\Wp\\Renewals"


def add(shop: Shop, who: Visitor, product: str, plan: str | None) -> str:
    """Send the product page's form."""
    number = str(shop.id[product])
    fields = {"add-to-cart": number, "quantity": "1", "wcsp_plan": "0" if plan is None else str(shop.id[plan])}
    return who.post(f"/?p={number}", fields)


def contracts(shop: Shop) -> list[int]:
    """Read the customer's subscriptions, the newest first."""
    numbers: list[int] = json.loads(
        shop.php(f"echo wp_json_encode(array_keys({CONTRACTS}::forCustomer({shop.id['buyer']})));")
    )
    return numbers


def signed_in(shop: Shop) -> Visitor:
    """Let the customer in."""
    who = shop.visitor()
    password = secrets.token_urlsafe()
    shop.php(f"wp_set_password('{password}', {shop.id['buyer']});")
    page = who.ask("/?pagename=my-account")[1]
    token = re.search(r'name="woocommerce-login-nonce" value="([^"]+)"', page)
    fields = {"username": "sam", "password": password, "login": "Log in"}
    who.post("/?pagename=my-account", fields | {"woocommerce-login-nonce": token[1] if token else ""})
    who.nonce = ""
    return who


def choose(shop: Shop, who: Visitor) -> None:
    """Choose how to buy, wrongly and rightly."""
    page = who.page(shop.id["coffee"])
    offered = [text in page for text in ("One-time purchase", "Monthly", "18.00", "Weekly")]
    shop.check("the page offers both plans and buying once", passed=all(offered), found=offered)
    status, answer = who.add(shop.id["club"])
    shop.check("a subscription can't be bought once", passed=status >= 400 and who.lines() == [], found=answer)
    add(shop, who, "club", "weekly")
    shop.check("nor on a plan it isn't offered on", passed=who.lines() == [], found=who.lines())
    guest = shop.visitor()
    add(shop, guest, "coffee", "monthly")
    status, answer = guest.pay()
    shop.check("a subscription needs an account", passed=status >= 400, found=answer)


def started(shop: Shop, who: Visitor) -> int:
    """Buy on a plan and pay: one subscription starts."""
    add(shop, who, "coffee", "monthly")
    shop.check("on the plan it costs the plan's price", passed=who.lines() == [PLAN], found=who.lines())
    status, answer = who.pay()
    number = at(answer, "order_id")
    shop.check("the order goes through", passed=status == 200 and isinstance(number, int), found=answer)
    shop.check("nothing starts before it is paid", passed=contracts(shop) == [], found=contracts(shop))
    together([lambda: shop.php(f"wc_get_order({number})->payment_complete();") for _ in range(3)])
    shop.check("paid, one subscription starts", passed=len(contracts(shop)) == 1, found=contracts(shop))
    return number if isinstance(number, int) else 0


def renewals(shop: Shop, contract: int) -> str:
    """List the renewal orders of a subscription: each one's status and total."""
    query = f"['limit' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'meta_key' => {RENEWALS}::CONTRACT, 'meta_value' => "
    return shop.php(
        f"foreach (wc_get_orders({query}'{contract}']) as $order) {{"
        "echo $order->get_status(), ' ', $order->get_total(), '|'; }"
    )


def renewed(shop: Shop) -> None:
    """Let the billing day come."""
    contract = contracts(shop)[0]
    run = f"echo {RENEWALS}::run({RENEWALS}::now()->modify('+32 days'));"
    shop.php(f"{RENEWALS}::run({RENEWALS}::now());")
    shop.check(
        "nothing is billed before its day", passed=renewals(shop, contract) == "", found=renewals(shop, contract)
    )
    made = sorted(together([lambda: shop.php(run) for _ in range(4)]))
    good = made == ["0", "0", "0", "1"] and renewals(shop, contract) == "pending 18.00|"
    shop.check("four runs at once bill once", passed=good, found=(made, renewals(shop, contract)))
    last = f"current(wc_get_orders(['limit' => 1, 'meta_key' => {RENEWALS}::CONTRACT, 'meta_value' => '{contract}']))"
    shop.php(f"{last}->update_status('on-hold');")
    shop.php(run)
    found = renewals(shop, contract)
    shop.check("a transfer on its way isn't billed again", passed=found == "on-hold 18.00|", found=found)
    together([lambda: shop.php(f"{last}->payment_complete();") for _ in range(3)])
    cycles = shop.php(f"echo {CONTRACTS}::get({contract})->cycles;")
    shop.check("its payment counts once", passed=cycles == "2", found=cycles)
    shop.php(run)
    found = renewals(shop, contract)
    shop.check("and the next bill waits for its day", passed=found == "processing 18.00|", found=found)


def repeated(shop: Shop, number: int) -> None:
    """Place the order again, then switch the plan off."""
    shop.php(f"wc_get_order({number})->update_status('completed');")
    who = signed_in(shop)
    address = f"wc_get_order({number})->get_view_order_url()"
    url: str = json.loads(shop.php(f"wp_set_current_user({shop.id['buyer']}); echo wp_json_encode({address});"))
    link = re.search(r'href="([^"]*order_again=[^"]*)"', who.ask(url.removeprefix(shop.site))[1])
    shop.check("the old order offers to be placed again", passed=link is not None)
    if link is not None:
        who.ask(link[1].replace("&#038;", "&").replace("&amp;", "&").removeprefix(shop.site))
    shop.check("ordered again it is on its plan", passed=who.lines() == [PLAN], found=who.lines())
    shop.php(f"wp_trash_post({shop.id['monthly']});")
    status, answer = who.pay()
    told = "offered on that plan" in str(answer)
    shop.check("a plan that is gone can't be ordered", passed=status >= 400 and told, found=answer)


def main() -> int:
    """Run every check; 1 when one failed."""
    shop = Shop(sys.argv[1], SETUP)
    who = signed_in(shop)
    choose(shop, who)
    number = started(shop, who)
    renewed(shop)
    repeated(shop, number)
    return shop.finish("WooSellingPlans", "wp-woo-selling-plans")


if __name__ == "__main__":
    sys.exit(main())
