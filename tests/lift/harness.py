"""Drives a throwaway LifeOS with Selenium and counts the work a person has to do."""

import glob
import json
import os
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

from selenium import webdriver
from selenium.common.exceptions import StaleElementReferenceException, TimeoutException
from selenium.webdriver.chrome.service import Service
from selenium.webdriver.common.by import By
from selenium.webdriver.common.keys import Keys
from selenium.webdriver.support import expected_conditions
from selenium.webdriver.support.ui import Select, WebDriverWait

WAIT_SECONDS = 8
WINDOW = "1400,950"

FETCH = """
const [path, method, body, done] = arguments;
(async () => {
  const state = await (await fetch('/state.php')).json();
  const response = await fetch(path, {method, headers: {'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf},
    body: body ? JSON.stringify(body) : undefined});
  const text = await response.text();
  done({status: response.status, body: text ? JSON.parse(text) : null});
})().catch(error => done({status: 0, body: String(error)}));
"""


class Work:
    """What one way of doing a job costs: actions, typing and page changes."""

    def __init__(self):
        self.actions = self.typed = self.pages = 0

    def __str__(self):
        return f"{self.actions} actions, {self.typed} characters, {self.pages} pages"


class App:
    def __init__(self, base, username, password, shots):
        self.base, self.shots, self.work = base, shots, Work()
        options = webdriver.ChromeOptions()
        options.binary_location = os.environ.get("LIFT_CHROME", "/usr/bin/google-chrome")
        for flag in ("--headless=new", f"--window-size={WINDOW}", "--no-first-run", "--lang=en-CA"):
            options.add_argument(flag)
        options.set_capability("goog:loggingPrefs", {"browser": "ALL"})
        self.driver = webdriver.Chrome(options=options, service=Service(find_driver(options.binary_location)))
        self.driver.set_script_timeout(20)
        self.driver.get(base + "/login.php")
        self.find("input:not([type=password]):not([type=hidden])").send_keys(username)
        self.find("input[type=password]").send_keys(password)
        self.find("button[type=submit]").click()
        self.until(lambda: "login" not in self.driver.current_url, "sign-in")

    # Looking does not count as work.
    def until(self, test, what):
        def attempt(_):
            try:
                return test()
            except StaleElementReferenceException:
                return False
        try:
            return WebDriverWait(self.driver, WAIT_SECONDS, 0.1).until(attempt)
        except TimeoutException:
            raise AssertionError(f"timed out waiting for {what}") from None

    def all(self, css):
        return [item for item in self.driver.find_elements(By.CSS_SELECTOR, css) if item.is_displayed()]

    def find(self, css, text=None):
        def match():
            return next((item for item in self.all(css) if text is None or text in label(item)), False)
        return self.until(match, css + (f" with “{text}”" if text else ""))

    def gone(self, css):
        self.until(lambda: not self.all(css), css + " to go away")

    def texts(self, css):
        return self.until(lambda: [item.text for item in self.all(css)], css)

    def shot(self, name):
        self.driver.save_screenshot(os.path.join(self.shots, name + ".png"))

    # Everything below counts.
    def open(self, page):
        self.work.pages += 1
        self.driver.get(self.base + "/#/" + page)

    def fresh(self, page):
        """Opens a page after seeding. The app keeps its data in memory, so this reloads it."""
        self.open(page)
        self.driver.refresh()

    def accept(self):
        """Answers the browser's “are you sure?” question."""
        WebDriverWait(self.driver, WAIT_SECONDS).until(expected_conditions.alert_is_present()).accept()
        self.work.actions += 1

    def click(self, css, text=None):
        item = self.find(css, text)
        self.driver.execute_script("arguments[0].scrollIntoView({block: 'center'})", item)
        self.until(item.is_enabled, css + " to be enabled")
        item.click()
        self.work.actions += 1

    def type(self, css, value, enter=False):
        item = self.find(css)
        item.send_keys(Keys.CONTROL, "a")
        item.send_keys(value + (Keys.ENTER if enter else ""))
        self.work.actions += 1
        self.work.typed += len(value)

    def date(self, css, iso):
        """Headless Chrome reads typed dates by locale, so set the value the way the date picker does."""
        self.driver.execute_script("""const [input, value] = arguments; input.value = value;
            for (const name of ['input', 'change']) input.dispatchEvent(new Event(name, {bubbles: true}))""", self.find(css), iso)
        self.work.actions += 1
        self.work.typed += len(iso)

    def choose(self, css, text):
        Select(self.find(css)).select_by_visible_text(text)
        self.work.actions += 1

    # Setup and checks talk to the app directly.
    def call(self, path, method="GET", body=None):
        reply = self.driver.execute_async_script(FETCH, path, method, body)
        if not 200 <= reply["status"] < 300:
            raise AssertionError(f"{method} {path} answered {reply['status']}: {str(reply['body'])[:200]}")
        return reply["body"]

    def saved(self, key):
        raw = self.call("/state.php")["data"].get(key)
        return json.loads(raw) if raw else None

    def seed(self, documents):
        for key, value in documents.items():
            revision = self.call("/state.php")["revisions"].get(key)
            self.call("/state.php", "PUT", {"key": key, "value": json.dumps(value), "revision": revision})

    def measure(self, job):
        """Runs one way of doing a job and returns what it cost."""
        self.work = done = Work()
        job()
        # What a scenario does afterwards, such as checking the result, is not part of the job.
        self.work = Work()
        return done

    def page_errors(self):
        return [entry["message"][:200] for entry in self.driver.get_log("browser")
                if entry["level"] == "SEVERE" and self.base in entry["message"]]


class Agent:
    """A connected agent, using its own limited token."""

    def __init__(self, app):
        self.base = app.base + "/api/v1/todo-agent/"
        self.token = app.call("/agent-tokens.php", "POST", {"name": "Lift agent"})["data"]["token"]

    def post(self, path, body):
        request = urllib.request.Request(self.base + path, json.dumps(body).encode(), {
            "Content-Type": "application/json", "Authorization": "Bearer " + self.token})
        try:
            with urllib.request.urlopen(request, timeout=10) as response:
                return json.load(response)["data"]
        except urllib.error.HTTPError as error:
            raise AssertionError(f"agent {path} answered {error.code}: {error.read()[:200]}") from None


def run_planner(app, token):
    """One round of the real planner, with its own token and nothing else of this machine."""
    folder = os.path.join(os.path.dirname(__file__), "..", "..", "planner")
    with tempfile.TemporaryDirectory() as state:
        env = {"PATH": os.environ["PATH"], "LIFEOS_BASE_URL": app.base, "PLANNER_TOKEN": token, "PLANNER_STATE_DIR": state,
               "PLANNER_SHOPPING_FILE": os.path.join(state, "none.json")}
        done = subprocess.run(["node", "src/index.js", "--once"], cwd=folder, env=env, capture_output=True, text=True, timeout=60, check=False)
    return done.stdout + done.stderr


def label(item):
    return " ".join(filter(None, (item.text, item.get_attribute("aria-label"), item.get_attribute("value"))))


def find_driver(chrome):
    """Uses LIFT_CHROMEDRIVER, or a cached driver for the installed Chrome. None lets Selenium find one."""
    if os.environ.get("LIFT_CHROMEDRIVER"):
        return os.environ["LIFT_CHROMEDRIVER"]
    major = os.popen(f"'{chrome}' --version").read().split()[-1].split(".")[0]
    cached = glob.glob(os.path.expanduser(f"~/.cache/selenium/chromedriver/*/{major}.*/chromedriver"))
    return cached[-1] if cached else None
