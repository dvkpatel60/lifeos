"""One demanding scenario per feature.

Each returns what the feature saves. "measured" means both ways were really done in the browser. "counted" means the
by-hand side follows from where the app keeps things, so read it as an estimate.
"""

import time
from datetime import date, timedelta

from harness import Agent

TODOS, BOARDS, GOALS, NOTES = "edi_todos_v1", "kanban_boards_v1", "edi_goals_v1", "edi_notepad_v1"

# The planner looks for work every ten seconds.
PLANNER_SECONDS = 40


def measured(what, hand, helped):
    return {"kind": "measured", "what": what, "hand": hand, "helped": helped}


def counted(what, hand, helped):
    return {"kind": "counted", "what": what, "hand": hand, "helped": helped}


def cost(what, helped):
    return {"kind": "cost", "what": what, "helped": helped}


def expect(actual, wanted, what):
    if actual != wanted:
        raise AssertionError(f"{what}: expected {wanted!r}, got {actual!r}")


def holds(condition, what):
    if not condition:
        raise AssertionError(what)


def today(app):
    return date.fromisoformat(app.call("/todo-plans.php")["data"]["today"])


def day(app, offset):
    return (today(app) + timedelta(days=offset)).isoformat()


def task(key, title, due="", priority="none", **more):
    return {"id": key, "title": title, "notes": "", "due": due, "priority": priority, "listId": None, "done": False,
            "subtasks": [], "createdAt": 1, "updatedAt": 1, "completedAt": None, **more}


def seed_todos(app, tasks, view="now"):
    app.seed({TODOS: {"tasks": tasks, "lists": [], "view": view, "sort": "smart"}})


def plan(app, key, **fields):
    app.call("/todo-plans.php?id=" + key, "PATCH", fields)


def todo(app, title):
    return next(item for item in app.saved(TODOS)["tasks"] if item["title"] == title)


def titles(app, css):
    return app.until(lambda: [item.text for item in app.all(css + " .task-title")], css)


def messy_week(app):
    """Twenty-four open to-dos. What matters most is not what is due first or flagged highest."""
    small = ["Sort the garage", "Clean the gutters", "Update the CV", "Back up photos", "Fix the shelf", "Find a podcast",
             "Return the jacket", "Read the manual", "Tidy the desk", "Try the new recipe", "Learn a card trick",
             "Repot the plant", "Organise receipts", "Watch the lecture"]
    tasks = [
        task("bill", "Pay the electricity bill", day(app, -2)),
        task("passport", "Renew the passport", day(app, 44)),
        task("photos", "Take passport photos"),
        task("tax", "File the tax return", day(app, 12)),
        task("gift", "Buy a birthday card", day(app, 3), "high"),
        task("table", "Book the restaurant", day(app, 2), "high"),
        task("film", "Pick a film", day(app, 1), "low"),
        task("car", "Wash the car", day(app, 4), "medium"),
        task("run", "Plan a long run"),
        task("call", "Call an old friend"),
        *[task(f"small{index}", title) for index, title in enumerate(small)],
    ]
    seed_todos(app, tasks)
    plan(app, "passport", estimate_minutes=90, lead_days=42, consequence=3)
    plan(app, "tax", estimate_minutes=600, consequence=3)
    plan(app, "film", consequence=0)
    plan(app, "run", estimate_minutes=45, dimension_id="health")
    return tasks


MATTER = ["Pay the electricity bill", "Renew the passport", "File the tax return"]


def now_view(app):
    """Pick the right next thing out of 24, when the most urgent one is due last because it takes six weeks."""
    tasks = messy_week(app)
    app.fresh("todo")
    app.click("#viewList button", "All tasks")
    simple = titles(app, "#taskList")
    app.click("#viewList button", "Do next")
    focus = titles(app, "#nowList")
    app.shot("now")
    holds(len(focus) <= 5, f"Do next shows {len(focus)} tasks")
    for title in MATTER:
        holds(title in focus, f"“{title}” is not in Do next: {focus}")
    ranked = app.call("/todo-plans.php")["data"]["tasks"]
    holds(all(row["reason"]["text"] in app.find("#nowList").text for row in ranked[:len(focus)]), "A task in Do next has no reason")
    expect([f"{row['id']}: {row['reason']['text']}" for row in ranked if row["id"] in ("film", "table", "gift", "car") and "need" in row["reason"]["values"]], [],
           "to-dos without an estimate that claim to need days")
    rank = {row["id"]: row["rank"] for row in ranked}
    holds(rank["passport"] < rank["film"], "“Pick a film”, harmless to miss, ranks above “Renew the passport”")
    holds(max(rank["table"], rank["gift"]) < rank["small0"], "A to-do due in days fell below one without a date")
    deepest = max(map(simple.index, MATTER)) + 1
    return [measured("tasks to read until the three that matter are found", deepest, max(map(focus.index, MATTER)) + 1),
            measured("tasks on screen", len(simple), len(focus))]


def plan_panel(app):
    """Turn a vague to-do into steps, a source and a safe date without writing any of them."""
    steps = [("Check the photo rules", 10), ("Get two photos taken", 30), ("Fill in form PPTC 054", 25), ("Post it with the fee", 15)]
    tasks = [task("passport", "Sort out the passport", day(app, 90))]
    seed_todos(app, tasks)
    plan(app, "passport", estimate_minutes=80, lead_days=30, state="proposed", proposed_due=day(app, 20),
         steps=[{"action": action, "minutes": minutes} for action, minutes in steps],
         sources=[{"url": "https://example.org/passport", "title": "Passport rules", "claim": "Takes 20 working days."}])

    def accept():
        app.fresh("todo")
        app.click("#restSection summary")
        app.click("#restSection .task")
        app.click(".plan button", "Use this date")
        app.click(".plan button", "Accept plan")
        app.until(lambda: len(todo(app, "Sort out the passport")["subtasks"]) == 4, "the steps to be saved")

    def by_hand():
        app.fresh("todo")
        app.click("#restSection summary")
        app.click("#restSection .task")
        app.date("#detailDue", day(app, 20))
        for action, _ in steps:
            app.type("#subtaskTitle", action, enter=True)
        app.until(lambda: len(todo(app, "Sort out the passport")["subtasks"]) == 4, "the steps to be saved")

    helped = app.measure(accept)
    expect(todo(app, "Sort out the passport")["due"], day(app, 20), "due date")
    app.shot("plan")
    app.fresh("todo")
    app.click(".task")
    expect(len(app.until(lambda: app.all("#subtaskList input[type=text], #subtaskList .subtask"), "subtasks")) >= 4, True, "steps after a reload")
    seed_todos(app, tasks)
    manual = app.measure(by_hand)
    return [measured("actions", manual.actions, helped.actions), measured("characters typed", manual.typed, helped.typed)]


def hand_off(app):
    """Hand work to an agent, answer its one question from Overview, and approve the result."""
    seed_todos(app, [task("sup", "Compare two electricity suppliers", day(app, 1), notes="Small flat, no gas."), *[task(f"n{i}", f"Other job {i}") for i in range(6)]])
    agent = Agent(app)
    app.fresh("todo")
    app.click(".task", "Compare two electricity suppliers")
    app.click(".handoff summary", "Get help with this")
    app.click(".handoff button", "Hand off")
    app.find(".handoff-status")
    claim = {"claim_id": agent.post("next/claim", {})["claim_id"]}
    agent.post("sup/ask", {**claim, "question": "Is a one-year contract fine?", "suggested_answer": "Yes, one year"})

    def answer():
        app.fresh("dashboard")
        holds("one-year contract" in app.find(".waiting").text, "Overview does not show the question")
        app.shot("handoff-question")
        app.click(".waiting .main", "Yes, one year")
        app.gone(".waiting")

    replied = app.measure(answer)
    claim = agent.post("next/claim", {})
    holds("Yes, one year" in str(claim), "The agent did not get the answer with its next claim")
    agent.post("sup/finish", {"claim_id": claim["claim_id"], "report": "The second one is 80 dollars a year cheaper."})
    expect(todo(app, "Compare two electricity suppliers")["done"], False, "done before approval")

    def approve():
        app.fresh("dashboard")
        app.click(".waiting a", "Review")
        holds("80 dollars" in app.find(".handoff").text, "The report is missing")
        app.click(".handoff button", "Approve and complete")
        app.until(lambda: todo(app, "Compare two electricity suppliers")["done"], "the to-do to be completed")

    approved = app.measure(approve)
    return [counted("to-dos to open to find what needs you", 7, 1), cost("actions to answer and approve", replied.actions + approved.actions)]


def chat(app):
    """Empty a busy head into one sentence and confirm everything at once."""
    due = day(app, 59)
    steps = ["Take photos", "Find the old passport", "Fill in the form", "Book a drop-off"]
    app.call("/finance-analysis.php", "POST", {"action": "save", "provider": "openai_compatible", "key": "", "model": "played", "baseUrl": "http://localhost:11434/v1"})
    Agent(app)

    def check():
        passport = app.until(lambda: todo(app, "Renew passport"), "the to-do")
        expect(passport["due"], due, "due date")
        expect([step["title"] for step in passport["subtasks"]], steps, "steps")
        expect(todo(app, "Call the dentist")["done"], False, "second to-do")
        request = app.call("/todo-handoffs.php?id=" + passport["id"])["data"]["handoff"]
        expect([request["state"], request["purpose"]], ["ready", "plan"], "planning request")

    def by_chat():
        app.fresh("todo")
        app.click(".ac-launch")
        app.type(".ac-input", "Renew my passport by March, list the steps and plan it. Also call the dentist.")
        app.click(".ac-send")
        app.find(".ac-proposal")
        app.shot("chat")
        expect([item for item in app.saved(TODOS)["tasks"]], [], "to-dos saved before confirming")
        app.click(".ac-confirm")
        app.gone(".ac-proposal")

    def by_hand():
        app.fresh("todo")
        app.type("#quickTitle", "Call the dentist", enter=True)
        app.type("#quickTitle", "Renew passport")
        app.date("#quickDue", due)
        app.click("#quickAdd button[type=submit]")
        app.click("#restSection summary")
        app.click("#restSection .task", "Renew passport")
        for step in steps:
            app.type("#subtaskTitle", step, enter=True)
        app.click(".handoff summary", "Get help with this")
        app.click(".handoff button", "Ask for a plan")
        app.find(".handoff-status")

    seed_todos(app, [])
    helped = app.measure(by_chat)
    check()
    app.driver.refresh()
    app.click(".ac-launch")
    app.click(".ac-dialog button", "Saved conversations")
    holds("passport" in app.find(".ac-history").text, "The conversation was not saved")
    seed_todos(app, [])
    manual = app.measure(by_hand)
    check()
    return [measured("actions", manual.actions, helped.actions), measured("characters typed", manual.typed, helped.typed)]


def set_amount(app, css, value):
    """An amount is saved when the field is left."""
    app.type(css, value, enter=True)
    app.until(lambda: app.find(css).is_enabled() and not app.all("#ai-features .status.error"), css + " to be saved")


def ai_controls(app):
    """See on one page what may use AI, cap what it all costs, and switch one feature off."""
    app.call("/finance-analysis.php", "POST", {"action": "save", "provider": "openai_compatible", "key": "", "model": "played", "baseUrl": "http://localhost:11434/v1"})
    spent = lambda ai: [ai["features"]["chat"]["spent"], ai["connections"][0]["spent"]]
    before = app.call("/finance-analysis.php")
    connection = before["connections"][0]["id"]
    app.call("/finance-analysis.php", "POST", {"action": "price", "id": connection, "model": "played", "input": 1, "output": 4})

    def cap():
        app.fresh("settings")
        app.click(".settings-nav a", "AI")
        app.type(f"#aiProviderLimit-{connection}", "0.01", enter=True)
        app.find("[data-feature=chat] .paused", "too little is left")

    capped = app.measure(cap)
    app.shot("ai-controls")
    expect([item.text for item in app.all("#ai-features h3")], ["Chat", "Email summary", "Finance suggestions", "Planner"], "features on the page")
    app.fresh("todo")
    app.click(".ac-launch")
    app.type(".ac-input", "What is open?")
    app.click(".ac-send")
    app.until(lambda: "monthly limit" in app.find("[data-lifeos-chat]").text, "chat to say why it stopped")
    # Chrome logs the refusal as an error; it is what this scenario asks for.
    holds(all("409" in error for error in app.page_errors()), "Only the limit may be refused")
    expect(spent(app.call("/finance-analysis.php")), spent(before), "what was spent past the limit")

    def switch_off():
        app.fresh("settings")
        app.click(".settings-nav a", "AI")
        app.click("[data-feature=chat] .switch")
        app.gone("[data-feature=chat] .feature-body")

    off = app.measure(switch_off)
    app.gone(".ac-launch")
    app.fresh("todo")
    app.find("#quickTitle")
    app.gone(".ac-launch")
    return [counted("places to look to see what uses AI", 4, 1), cost("actions to cap one provider", capped.actions), cost("actions to switch a feature off", off.actions)]


def planner(app):
    """Connect the planner with the saved AI provider, get a plan from it, and let the monthly limit stop it."""
    app.call("/finance-analysis.php", "POST", {"action": "save", "provider": "openai_compatible", "key": "", "model": "played", "baseUrl": "http://localhost:11434/v1"})
    seed_todos(app, [task("tax", "File the tax return", day(app, 2))])

    def connect():
        app.fresh("settings")
        app.click(".settings-nav a", "AI")
        app.click("[data-feature=planner] .switch")
        set_amount(app, "#aiLimit-planner", "2")
        set_amount(app, "#aiPriceInput-planner", "1")
        set_amount(app, "#aiPriceOutput-planner", "4")

    def ask_for_plan():
        app.fresh("todo")
        app.click(".task", "File the tax return")
        app.click(".handoff button", "Plan it")
        app.find(".handoff-status")

    settings = lambda: app.call("/finance-analysis.php")
    planners = lambda: [agent["revoked_at"] is None for agent in app.call("/agent-tokens.php")["data"] if agent["name"] == "LifeOS planner"]
    setup = app.measure(connect)
    app.until(lambda: settings()["plannerPresence"] == "running", "LifeOS to start its planner", PLANNER_SECONDS)
    app.until(lambda: "is running" in app.find("#plannerPresence").text, "Settings to say so", PLANNER_SECONDS)
    app.click("#plannerNotes summary")
    app.click("#plannerNotes .name", "shopping")
    app.find("#plannerNotes textarea")
    app.shot("planner-settings")
    helped = app.measure(ask_for_plan)
    app.until(lambda: any("Accept plan" in button.text for button in app.all(".plan button")), "the plan, without a reload", PLANNER_SECONDS)
    # Only the agent hands in a draft; the fixed order of work for models without tools cannot.
    app.find(".handoff", "Slips to collect")
    app.shot("planner-plan")
    app.click(".plan button", "Accept plan")
    app.until(lambda: len(todo(app, "File the tax return")["subtasks"]) == 3, "the steps to be saved")

    # Four answers of 1,000 and 500 tokens, at 1 and 4 dollars per million.
    use = settings()["features"]["planner"]
    expect([use["state"], round(use["spent"], 6)], ["ready", 0.012], "what the plan cost")
    app.call("/finance-analysis.php", "POST", {"action": "feature", "feature": "planner", "limit": 0.01})
    expect(planners(), [True], "working planners after a new limit")
    app.fresh("settings")
    app.click(".settings-nav a", "AI")
    app.find("[data-feature=planner] .paused", "too little is left")
    app.click("[data-feature=planner] .switch")
    app.gone("[data-feature=planner] .feature-body")
    expect([settings()["plannerPresence"], planners()], ["off", [False]], "the access of a planner that is switched off")
    return [cost("actions to set up once", setup.actions), cost("actions to ask for a plan", helped.actions)]


def priorities(app):
    """Say once what matters most, see what that changes before saving, and let the app check itself against your own choices."""
    parts = {"Pay the hydro bill": "finance", "Compare savings accounts": "finance", "Review the budget": "finance", "Go for a run": "health",
             "Book a check-up": "health", "Call Mum": "relationships", "Plan a dinner with friends": "relationships"}
    seed_todos(app, [task(f"p{index}", title, day(app, 1) if "hydro" in title else "") for index, title in enumerate(parts)])
    for index, dimension in enumerate(parts.values()):
        plan(app, f"p{index}", dimension_id=dimension)

    def put_health_first():
        app.fresh("settings")
        app.click(".settings-nav a", "Priorities")
        # Health starts second, after Religion & Spirituality.
        app.click("#priorities [aria-label='Move Health up']")
        app.find("#orderPreview .moved", "Go for a run")
        app.shot("priorities-preview")
        app.click("#saveOrder")
        app.find("#priorities .status", "Saved")

    chosen = app.measure(put_health_first)
    app.fresh("todo")
    first = app.until(lambda: len(app.all("#nowList .task")) >= 3 and [item.text for item in app.all("#nowList .task")][:3], "Do next")
    holds("hydro" in first[0], "The bill due tomorrow lost its place to the order")
    holds("run" in first[1] and "check-up" in first[2], "Do next does not follow the order: " + " / ".join(first))

    # Someone who would rather see people than exercise.
    wants = ["hydro", "Mum", "friends"]
    app.fresh("settings")
    app.click(".settings-nav a", "Priorities")
    app.click("#checkOrder")
    while app.all("#orderQuestion"):
        options = app.all("#orderQuestion .choice")
        asked = [option.text for option in options]
        pick = next((index for want in wants for index, text in enumerate(asked) if want in text), 0)
        options[pick].click()
        app.until(lambda: app.all("#orderResult") or [item.text for item in app.all("#orderQuestion .choice")] not in ([], asked), "the next question")
    app.find("#orderResult", "agreed with you")
    app.shot("priorities-check")
    saved = app.call("/dimension-order.php")["data"]["order"]
    expect(saved[0], "health", "the order after a check, which never changes it")
    app.call("/dimension-order.php", "POST", {"action": "save", "order": None})
    return [cost("actions to put one part of life first", chosen.actions), counted("todos to move by hand", 2, 0)]


def about_you(app):
    """Write something about yourself once, and have every later plan for that part of life start from it."""
    def write():
        app.fresh("settings")
        app.click(".settings-nav a", "Priorities")
        app.click("[data-about=finance] summary")
        app.find("#aboutLine-finance").send_keys("No accountant yet")
        app.click("[data-about=finance] form button", "Add")
        app.find("[data-about=finance] li", "No accountant yet")

    once = app.measure(write)
    app.find("#aboutLine-finance").send_keys("Owes money to a friend")
    app.click("[data-about=finance] form button", "Add")
    app.find("[data-about=finance] li", "Owes money")
    app.all("[data-about=finance] li input")[1].click()
    saved = lambda: app.call("/about-you.php")["data"]["finance"]["lines"]
    app.until(lambda: [line["private"] for line in saved()] == [False, True], "the private mark to be saved")
    app.shot("about-you")
    return [cost("actions to say it once", once.actions), counted("plans that have to ask again", 1, 0)]


def revisions(app):
    return {"edi_obligations_v1": None, **app.call("/state.php")["revisions"]}


def ensure_bill(app, title, due, amount):
    first = today(app)
    if title in [item["title"] for item in app.call(f"/finance-obligations.php?start={first}&end={first}")["data"]["plans"]]:
        return
    app.call("/finance-obligations.php", "POST", {"action": "create", "plan": {
        "title": title, "payee": "", "direction": "debt", "startDate": due, "notes": "", "frequency": "monthly", "interval": 1,
        "type": "recurring", "amount": amount, "optional": False, "count": None, "endDate": None}, "revisions": revisions(app)})


def spread_out(app):
    """Deadlines in four places: to-dos, a board, a goal and a bill."""
    seed_todos(app, [task("slip", "Send the slip", day(app, 0)), task("late", "Return the library book", day(app, -3)),
                     task("tax", "File the tax return", day(app, 9))])
    plan(app, "tax", estimate_minutes=600, lead_days=21, consequence=3)
    app.seed({BOARDS: {"activeBoardId": "home", "allProjects": False, "boards": [{"id": "home", "name": "Kitchen", "description": "", "labelDefs": [], "columns": [
        {"id": "todo", "name": "To Do", "cards": [{"id": "tiles", "title": "Order the tiles", "dueDate": day(app, 0), "dueTime": "", "labelIds": [], "checklist": [], "completed": False}]},
        {"id": "done", "name": "Done", "cards": []}]}]}})
    app.seed({GOALS: {"goals": [{"id": "race", "title": "Run a half-marathon", "category": "Health", "priority": "high", "status": "active", "deadline": day(app, 0),
                       "createdAt": 1, "updatedAt": 1, "measures": [], "progressSource": "checklist", "tasks": [{"id": "t1", "title": "Run 10 km", "done": False}]}]}})
    ensure_bill(app, "Rent", day(app, 0), 1500)


DEADLINES = ["Send the slip", "Return the library book", "File the tax return", "Order the tiles", "Run a half-marathon", "Rent"]


def alerts(app):
    """See every deadline that needs you in one place, and jump straight to the record."""
    spread_out(app)
    app.fresh("focus")

    def look():
        app.click("#dueBell")
        app.until(lambda: all(title in app.find("#duePanel").text for title in DEADLINES), "all six deadlines in the bell")

    helped = app.measure(look)
    rows = app.texts(".due-item")
    app.shot("alerts")
    for title in DEADLINES:
        expect(sum(title in row for row in rows), 1, f"times “{title}” is listed")
    app.click(".due-item", "Order the tiles")
    expect(app.until(lambda: app.find("#cardTitle").get_attribute("value"), "the card"), "Order the tiles", "opened card")
    return [counted("pages to check for deadlines", 4, 1), cost("actions to see all six", helped.actions)]


def calendar(app):
    """Plan one day from every source, then find only what is overdue."""
    spread_out(app)
    app.fresh("calendar")
    app.until(lambda: all(title in app.find("#dayTasks").text for title in ("Order the tiles", "Rent")), "the card and the bill")
    app.shot("calendar")
    holds("Send the slip" in app.find("#dayTasks").text,
          f"A to-do due today is not on the calendar, and it says {app.find('#overdueCount').text} overdue while a to-do is 3 days late")
    expect(app.find("#overdueCount").text, "1", "overdue count")
    app.click("#overdueBtn")
    shown = app.until(lambda: [item.text for item in app.all("main .calendar-event, main .schedule-task")], "overdue items")
    holds(all("Return the library book" in item for item in shown), f"The overdue filter also shows {shown}")
    app.click("main .schedule-task", "Return the library book")
    app.until(lambda: app.find("#detailTitle").get_attribute("value") == "Return the library book", "the to-do to open")
    return [counted("pages to check to plan today", 3, 1)]


def overview(app):
    """Come back after a break and see the day, what is late, and find one thing by name."""
    spread_out(app)
    app.fresh("dashboard")
    board = app.until(lambda: (lambda text: "Order the tiles" in text and "Send the slip" in text and text)(app.find("#overview-planner").text), "today in the planner")
    holds("Return the library book" in board, "The overdue to-do is missing from Overview")
    app.shot("overview")
    found = app.measure(lambda: app.type("#overview-search", "tiles"))
    app.until(lambda: "Send the slip" not in app.find("#overview-planner").text, "the search to filter")
    app.click(".plan-item", "Order the tiles")
    expect(app.until(lambda: app.find("#cardTitle").get_attribute("value"), "the card"), "Order the tiles", "opened card")
    return [counted("pages to check after a break", 4, 1), cost("actions to open one item by name", found.actions + 1)]


def dues(app):
    """What is owed this month and next."""
    first = today(app).replace(day=1)
    last = (first + timedelta(days=62)).replace(day=1) - timedelta(days=1)
    return app.call(f"/finance-obligations.php?start={first}&end={last}")["data"]["occurrences"]


def finance(app):
    """Pay a monthly bill once: the expense, the balance and next month look after themselves."""
    ensure_bill(app, "Internet", day(app, 0), 90)
    app.fresh("finance")

    bill = next(item for item in dues(app) if item["title"] == "Internet")

    def pay():
        app.click(f"[data-pay='{bill['id']}']")
        app.until(lambda: app.all("#obPayDialog"), "the payment form")
        category = app.find("#obPayCategory")
        if not category.get_attribute("value"):
            app.driver.execute_script("arguments[0].selectedIndex = [...arguments[0].options].findIndex(o => o.value === 'loans' || /Bills/.test(o.text)); arguments[0].dispatchEvent(new Event('change', {bubbles: true}))", category)
            app.work.actions += 1
        app.shot("finance")
        app.click("#obSavePayment")
        app.gone("#obPayDialog")

    helped = app.measure(pay)
    expect([item["status"] == "paid" for item in dues(app) if item["title"] == "Internet"], [True, False], "this month paid, next month open")
    periods = app.saved("daramd_periods_v1")
    booked = [entry for period in periods.values() for entry in period.get("expenses", []) if "Internet" in str(entry)]
    expect(len(booked), 1, "expenses booked")
    return [counted("records to update yourself", 3, 1), cost("actions to pay", helped.actions)]


def goals_and_habits(app):
    """Tick one habit and see the goal, Growth and the streak move without touching them."""
    habits = app.call("/habittify/api.php?route=habits")["habits"]
    exercise = next(item for item in habits if item["name"] == "Exercise")
    app.seed({GOALS: {"goals": [{"id": "fit", "title": "Exercise 24 days a month", "category": "Health", "priority": "high", "status": "active", "startDate": day(app, -1), "deadline": day(app, 60),
                       "createdAt": 1, "updatedAt": 1, "measures": [], "tasks": [], "progressSource": "habit",
                       "habitProgress": {"habitId": str(exercise["id"]), "habitName": "Exercise", "targetDays": 4}}]}})
    app.fresh("goals")
    before = app.find(".goal-card-pct").text
    app.measure(lambda: (app.open("habittify"), app.click(f"[data-toggle-today='{exercise['id']}']")))
    logs = f"/habittify/api.php?route=logs&start={day(app, 0)}&end={day(app, 0)}"
    app.until(lambda: exercise["id"] in (app.call(logs)["logs"] or {}).get(day(app, 0), []), "the habit to be saved")
    app.open("goals")
    after = app.until(lambda: app.find(".goal-card-pct").text != before and app.find(".goal-card-pct").text, "goal progress to move")
    app.shot("goals")
    return [counted(f"places to record it (goal went from {before} to {after})", 2, 1)]


def kanban(app):
    """Finish a card and have its deadline stop asking for attention everywhere."""
    spread_out(app)
    app.fresh("kanban")
    finished = lambda: any(card.get("completed") for column in app.saved(BOARDS)["boards"][0]["columns"] for card in column["cards"])

    def complete(close):
        app.click(".card", "Order the tiles")
        app.click("#cardCompleted")
        app.click(close)
        app.gone("#cardModal")

    complete("#closeCardModal")
    app.until(finished, "the ticked card to be saved when it is closed with ×")
    app.shot("kanban")
    app.open("calendar")
    app.until(lambda: "Rent" in app.find("#dayTasks").text, "the agenda")
    holds(not [item for item in app.all("#dayTasks button:not(.completed)") if "Order the tiles" in item.text], "The finished card is still open on the calendar")
    app.click("#dueBell")
    app.until(lambda: "Send the slip" in app.find("#duePanel").text, "the bell")
    holds("Order the tiles" not in app.find("#duePanel").text, "The finished card still raises an alert")
    return [counted("places to clear the deadline", 3, 1)]


def notepad(app):
    """Overwrite an important note, leave, come back, and still get the old text back."""
    original = "Landlord agreed: new window by March, rent frozen until then."
    app.seed({NOTES: {"notes": [{"id": "lease", "title": "Lease call", "body": original, "format": "markdown", "updatedAt": 1}], "activeId": "lease", "sort": "manual"}})
    app.fresh("notepad")
    body = lambda: app.saved(NOTES)["notes"][0]["body"]
    app.type("#notepadInput", "oops")
    app.until(lambda: "oops" in body() and original not in body(), "the overwrite to be saved")
    app.open("dashboard")
    app.open("notepad")

    def restore():
        app.click("#noteHistory")
        rows = app.until(lambda: app.all("[data-revision]"), "saved versions")
        for index in range(len(rows)):
            app.driver.execute_script("arguments[0].click()", app.all("[data-revision]")[index])
            app.work.actions += 1
            app.until(lambda: app.find(".revision-restore").is_enabled(), "the preview")
            if original in preview(app):
                break
        app.shot("notepad")
        app.click(".revision-restore")
        app.accept()
        app.until(lambda: original in body(), "the old text to come back")

    helped = app.measure(restore)
    return [counted("characters to remember and retype", len(original), helped.typed), cost("actions", helped.actions)]


def preview(app):
    return app.driver.execute_script("""const box = document.querySelector('.revision-detail');
        return [box.innerText, ...[...box.querySelectorAll('textarea')].map(item => item.value)].join(' ')""")


def growth(app):
    """Get interrupted halfway through a weekly review, lose nothing, and see last week's intention."""
    app.fresh("growth")
    app.click("#reviewBtn")
    app.click("#reviewNext")
    app.type("[id^='review-next-']", "Call grandma on Sunday")
    app.click(".review-close")
    app.open("finance")
    app.open("growth")
    app.click("#reviewBtn")
    kept = app.until(lambda: app.driver.execute_script("return [...document.querySelectorAll(\"[id^='review-next-']\")].map(item => item.value).find(Boolean)"), "the draft")
    expect(kept, "Call grandma on Sunday", "draft after the interruption")
    while not app.all("#saveReview"):
        app.click("#reviewNext")
    app.shot("growth")
    app.click("#saveReview")
    app.until(lambda: (app.saved("edi_growth_v1") or {}).get("reviews"), "the review to be saved")
    app.driver.refresh()
    app.click("#reviewBtn")
    app.click("#reviewNext")
    holds("Call grandma on Sunday" in app.find(".review-previous").text, "Last week's intention is not shown")
    return [counted("things to remember until next week", 1, 0)]


def time_log(app):
    """Start the clock, wander through other pages, and still get an honest record."""
    before = len(app.call("/time-logs.php")["entries"])
    app.fresh("focus")
    app.click(".log-focus .log-primary", "Start logging")
    for page in ("todo", "finance", "notepad"):
        app.open(page)
        holds("is-running" in app.find(".log-nav").get_attribute("class"), f"The running timer is not visible on {page}")
    first = app.find(".log-nav").text
    app.until(lambda: app.find(".log-nav").text != first, "the clock to keep counting")
    app.driver.refresh()
    app.until(lambda: "is-running" in app.find(".log-nav").get_attribute("class"), "the timer after a reload")
    app.shot("timer")
    app.click(".log-nav")
    app.click(".workspace-log-dialog .stop")
    app.until(lambda: app.call("/time-logs.php")["active"] is None, "the timer to stop")
    expect(len(app.call("/time-logs.php")["entries"]) - before, 1, "entries saved")

    ended = int((time.time() - 600) * 1000)
    app.seed({"edi_focus_v1": {"mode": "focus", "deadline": ended, "remaining": 1500, "round": 0, "history": [], "lengths": {"focus": 25, "short": 5, "long": 15}}})
    app.fresh("focus")
    sessions = lambda: [row for row in app.call("/time-logs.php")["entries"] if row["title"] == "Focus session"]
    app.until(sessions, "the finished focus session in the time log")
    app.driver.refresh()
    app.until(lambda: app.find("#completed").text == "1", "the focus page after a reload")
    expect(len(sessions()), 1, "focus sessions logged")
    app.click(".log-nav")
    app.shot("focus-session")
    return [counted("times to note down", 4, 0)]


def undo(app):
    """Delete the wrong to-do, subtasks and all, and take it back."""
    seed_todos(app, [task("trip", "Plan the trip", notes="Flights held until Friday.", subtasks=[{"id": "a", "title": "Book the flight", "done": True}, {"id": "b", "title": "Ask for leave", "done": False}])])
    app.fresh("todo")
    before = todo(app, "Plan the trip")
    app.click("#nowList .task")
    app.click("#deleteTask")
    app.until(lambda: not app.saved(TODOS)["tasks"], "the to-do to be deleted")
    app.shot("undo")
    app.click("#toast button")
    app.until(lambda: app.saved(TODOS)["tasks"], "the to-do to come back")
    after = todo(app, "Plan the trip")
    for field in ("notes", "subtasks", "due", "priority"):
        expect(after[field], before[field], field)
    return [counted("details to rebuild from memory", 3, 0)]


SCENARIOS = {
    "Do next": now_view, "Priorities": priorities, "About you": about_you, "Plan": plan_panel, "Agents": hand_off, "Chat": chat, "Planner": planner, "AI features": ai_controls, "Alerts": alerts, "Calendar": calendar, "Overview": overview,
    "Finance": finance, "Goals and habits": goals_and_habits, "Kanban": kanban, "Notepad": notepad, "Growth review": growth,
    "Time log": time_log, "Undo": undo,
}
