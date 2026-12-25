# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""A shop to check a plugin in, over HTTP as its visitors see it. The same file in every companion plugin."""

import json
import os
import re
import shlex
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
from collections.abc import Callable
from concurrent.futures import ThreadPoolExecutor
from threading import Barrier

type Json = dict[str, "Json"] | list["Json"] | str | int | float | bool | None

STORE = "/?rest_route=/wc/store/v1/"
ADDRESS = {
    "first_name": "Alex",
    "last_name": "Demo",
    "address_1": "12 Sample Street",
    "city": "Regina",
    "state": "SK",
    "postcode": "S4P 3Y2",
    "country": "CA",
}
OPEN_SHOP = """
update_option('woocommerce_coming_soon', 'no');
update_option('woocommerce_default_country', 'CA:SK');
update_option('woocommerce_currency', 'CAD');
update_option('woocommerce_bacs_settings', ['enabled' => 'yes', 'title' => 'Bank transfer']);
"""


def at(value: Json, *path: str | int) -> Json:
    """Read a value inside a JSON answer; None when it isn't there."""
    for step in path:
        if isinstance(value, dict) and isinstance(step, str):
            value = value.get(step)
        elif isinstance(value, list) and isinstance(step, int) and -len(value) <= step < len(value):
            value = value[step]
        else:
            return None
    return value


class Visitor:
    """One person's browser, with its own cookies and so its own cart."""

    def __init__(self, site: str) -> None:
        """Start with an empty cart."""
        self.site = site
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor())
        self.nonce = ""
        self.address = ""

    def ask(self, path: str, data: bytes | None = None, headers: dict[str, str] | None = None) -> tuple[int, str]:
        """GET an address or POST to it: the status and the page. Keeps the token WooCommerce wants with a POST."""
        request = urllib.request.Request(self.site + path, data, headers or {})
        try:
            with self.opener.open(request, timeout=120) as answer:
                self.nonce = answer.headers.get("Nonce") or self.nonce
                self.address = answer.url.removeprefix(self.site)
                return answer.status, answer.read().decode()
        except urllib.error.HTTPError as answer:
            return answer.code, answer.read().decode()

    def page(self, product: int) -> str:
        """Read a product's page."""
        return self.ask(f"/?p={product}")[1]

    def post(self, path: str, fields: dict[str, str]) -> str:
        """Send a classic form and read the page that comes back."""
        return self.ask(path, urllib.parse.urlencode(fields).encode())[1]

    def buy(self, product: int, fields: dict[str, str]) -> str:
        """Send a product page's form to the page's own address: WordPress has a 404 page for one sent to `/?p=`."""
        self.page(product)
        return self.post(self.address, {"add-to-cart": str(product), "quantity": "1"} | fields)

    def store(self, route: str, body: Json = None) -> tuple[int, Json]:
        """Ask the Store API, as the block cart and checkout do; with a body it is a POST."""
        if body is None:
            status, text = self.ask(STORE + route)
        else:
            if not self.nonce:
                self.ask(STORE + "cart")
            headers = {"Content-Type": "application/json", "Nonce": self.nonce}
            status, text = self.ask(STORE + route, json.dumps(body).encode(), headers)
        try:
            return status, json.loads(text)
        except json.JSONDecodeError:
            return status, text

    def add(self, product: int, quantity: int = 1, **more: Json) -> tuple[int, Json]:
        """Put a product in the cart as the blocks do."""
        return self.store("cart/add-item", {"id": product, "quantity": quantity, **more})

    def lines(self) -> list[tuple[str, int, int]]:
        """Read the cart: each line's name, quantity and total in cents."""
        items = at(self.store("cart")[1], "items")
        return [
            (str(at(item, "name")), int(str(at(item, "quantity"))), int(str(at(item, "totals", "line_total"))))
            for item in (items if isinstance(items, list) else [])
        ]

    def change(self, line: int, quantity: int) -> tuple[int, Json]:
        """Change how many of a line are in the cart."""
        key = at(self.store("cart")[1], "items", line, "key")
        return self.store("cart/update-item", {"key": key, "quantity": quantity})

    def pay(self, method: str = "bacs") -> tuple[int, Json]:
        """Send the block checkout."""
        billing = ADDRESS | {"email": "alex@example.com"}
        order: dict[str, Json] = {"billing_address": {**billing}, "shipping_address": {**ADDRESS}}
        return self.store("checkout", {**order, "payment_method": method})


def together[T](jobs: list[Callable[[], T]]) -> list[T]:
    """Do everything at the same moment."""
    start = Barrier(len(jobs))

    def run(job: Callable[[], T]) -> T:
        start.wait()
        return job()

    with ThreadPoolExecutor(len(jobs)) as pool:
        return list(pool.map(run, jobs))


class Shop:
    """The site, and what went wrong so far."""

    def __init__(self, site: str, setup: str) -> None:
        """Open the shop. The setup is PHP that echoes the ids it made, as a JSON object."""
        self.site = site
        self.failed = 0
        self.id: dict[str, int] = json.loads(self.php(OPEN_SHOP + setup))

    def wp(self, *args: str) -> str:
        """Run a wp command."""
        done = subprocess.run([*shlex.split(os.environ["WP"]), *args], capture_output=True, text=True, check=False)
        if done.returncode:
            sys.exit(f"wp {args[0]}: {done.stderr}{done.stdout}")
        return done.stdout.strip()

    def php(self, code: str) -> str:
        """Run PHP in the site and read what it echoes."""
        return self.wp("eval", code)

    def visitor(self) -> Visitor:
        """Let somebody new in."""
        return Visitor(self.site)

    def check(self, what: str, *, passed: bool, found: object = "") -> None:
        """Report one check."""
        self.failed += not passed
        print(f"ok    {what}" if passed else f"FAIL  {what}\n      found: {str(found)[:900]}")

    def finish(self, *ours: str) -> int:
        """Look for the plugin in the error log and count what failed: 1 when anything did."""
        text = self.php("$log = WP_CONTENT_DIR . '/debug.log'; echo is_file($log) ? file_get_contents($log) : '';")
        lines = [line for line in text.splitlines() if re.search("|".join(map(re.escape, ours)), line)]
        self.check("nothing of ours in the error log", passed=not lines, found=lines)
        print(f"{self.failed} failed")
        return 1 if self.failed else 0
