"""MOSH V24 booking rules. One private command per request, never a web server."""
from bisect import bisect_left
from contextlib import contextmanager
import datetime as dt
import json
import os
from pathlib import Path
import re
import secrets
import sqlite3
import sys
from threading import RLock
from urllib.parse import urlsplit

DAMASCUS = dt.timezone(dt.timedelta(hours=3))
MEDIA = re.compile(r"/media/([a-f0-9]{48})")
FIELDS = {"code", "gov", "area", "address", "size", "label", "light", "image", "video", "period", "note"}
STATE_KEYS = ("companies", "boards", "manual", "offers", "bookings", "prefs", "quotes")
MAX_IMAGE = 10 * 1024 * 1024
MAX_STATE = 40 * 1024 * 1024
NOT_FOUND = "الرابط غير موجود."
INVALID = "بيانات غير صحيحة. راجع الحقول وحاول مجدداً."
STALE = "تغيّرت البيانات من جهاز آخر. حدّث الصفحة قبل المتابعة."
BUSY = "أحد الأوجه لم يعد متاحاً لهذه الفترة. حدّث القائمة وراجع اختيارك."
UNIQUE = "يوجد تكرار في الأرقام أو المعرّفات. راجع البيانات."
BAD_DATE = "يجب أن يبدأ الحجز وينتهي ضمن دورات الشركة الكاملة."
BAD_DAYS = "اختر تاريخاً من بداية عمل الشركة وحدّد مدة الحجز بيوم واحد على الأقل."
PENDING = "الحجز بلا مدة متاح مبدئياً فقط للشركات ذات التوفّر التلقائي."
NEED_DAYS = "حدّد تاريخ البداية والمدة بالأيام لتأكيد الحجز المبدئي."
NO_INSTALL = "أعد اللوحة أو الوجه إلى الخدمة قبل تسجيل التركيب أو تعديل بياناته."
CLOSED = "هذا العرض مغلق. تواصل مع فريق موش للحصول على عرض جديد."
PAIR = "هذه اللوحة تُحجز بوجهيها معاً. اختر الوجهين لنفس الفترة وبنفس حالة الحجز."
CONFIRMED = "تم تأكيد الحجز"
OTHER_CLIENT = "تم تأكيد الحجز لعميل آخر"
NAME_DIGITS = str.maketrans("٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹", "01234567890123456789")


def client_key(name):
    return " ".join(name.split()).lower().translate(NAME_DIGITS)


class Problem(Exception):
    def __init__(self, status, message):
        self.status = status
        super().__init__(message)


def check(test, message=INVALID, status=400):
    if not test:
        raise Problem(status, message)


def decode(raw):
    try:
        data = json.loads(raw.decode("utf-8-sig"), parse_constant=lambda _: None)
        check(isinstance(data, dict))
        return data
    except (ValueError, UnicodeError, RecursionError):
        raise Problem(400, INVALID)


def encode(obj):
    try:
        return json.dumps(obj, ensure_ascii=False, separators=(",", ":"), allow_nan=False).encode("utf-8")
    except (RecursionError, UnicodeError, ValueError):
        raise Problem(400, INVALID)


def day(s, message=BAD_DATE):
    check(isinstance(s, str) and len(s) == 10, message)
    try:
        t = dt.date.fromisoformat(s)
        check(t.isoformat() == s, message)
        return t
    except ValueError:
        raise Problem(400, message)


def records(rows):
    check(isinstance(rows, list))
    result = {}
    for obj in rows:
        check(isinstance(obj, dict))
        key = obj.get("id")
        check(isinstance(key, str) and 0 < len(key.strip()) <= 256)
        check(key not in result, UNIQUE)
        result[key] = obj
    return result


def strings(row, *keys):
    check(all(isinstance(row.get(key, ""), str) for key in keys))


def selected_indices(selected, count):
    check(isinstance(selected, list) and len(selected) <= count)
    check(all(type(i) is int and 0 <= i < count for i in selected))
    check(len(set(selected)) == len(selected))


def pair_mode(record):
    mode = record.get("pairMode", "default")
    check(mode in ("default", "together", "separate"), "خيار ربط الوجهين غير صالح.")
    return mode


def money(value):
    # The staff app stores money in cents, within JavaScript's safe integer range.
    check(type(value) is int and 0 <= value <= 2**53 - 1, "راجع مبالغ عرض السعر.")


class Snapshot:
    """Immutable after validation. Lookups for public requests contain no private output."""
    def __init__(self, state, previous=None, media_ids=None, submitted_token=None):
        state.setdefault("quotes", [])  # Older databases contain only the original offers.
        self.data = state
        self.faces, self.offers, self.confirmed, self.manual = {}, {}, {}, {}
        self.empty_periods = {}
        self.image_refs = {}
        self.prior_items = {}
        self.pending_bookings = set()
        self.pairs, self.group_indices, self.referenced = {}, {}, set()
        self.double_faces, self.forced_links, self.booking_modes = {}, set(), {}
        check(isinstance(state.get("prefs"), dict) and isinstance(state.get("manual"), dict))
        check(type(state["prefs"].get("flatList", False)) is bool)
        self.companies = records(state.get("companies"))
        for cid, c in self.companies.items():
            check("@" not in cid and type(c.get("auto")) is bool)
            check(type(c.get("days")) is int and 1 <= c["days"] <= 366, BAD_DATE)
            strings(c, "name")
            check(c.get("name", "").strip())
            day(c.get("start"))

        def image(owner, path):
            self.image_refs[owner] = path
            if path:
                check(MEDIA.fullmatch(path))
                if media_ids is not None:
                    check(path[7:] in media_ids, "إحدى الصور غير موجودة. أعد رفعها.")

        codes, maintenance_imports = set(), set()
        self.boards = records(state.get("boards"))
        for board in self.boards.values():
            strings(board, "code", "company", "gov", "area", "address", "size", "light", "note", "publicNote")
            check(board.get("company") in self.companies and type(board.get("out", False)) is bool)
            check(type(board.get("bookingDuringMaintenance", False)) is bool)
            code = board.get("code", "").strip().casefold()
            check(code and code not in codes, "رقم موش مكرّر أو فارغ.")
            codes.add(code)
            faces = records(board.get("faces"))
            check(faces)
            # Only a new board and entirely new faces can arrive with an existing
            # confirmation during maintenance. A saved flag never grants availability.
            if (previous and board.get("out") and board.get("bookingDuringMaintenance")
                    and self.companies[board["company"]]["auto"] and board["id"] not in previous.boards
                    and previous.faces.keys().isdisjoint(faces)):
                maintenance_imports.add(board["id"])
            check(type(board.get("paired", False)) is bool)
            if board.get("paired"):
                check(len(faces) == 2, PAIR)
            if len(faces) == 2:
                members = frozenset(faces)
                for fid in members:
                    self.double_faces[fid] = members
                    if board.get("paired"):
                        self.pairs[fid] = members
            for fid, face in faces.items():
                check(fid not in self.faces, UNIQUE)
                self.faces[fid] = (board, face)
                strings(face, "image", "label", "video", "address")
                image(("board", board["id"], fid), face.get("image"))
                link = face.get("video", "")
                if link:
                    try:
                        parsed = urlsplit(link)
                        check(parsed.scheme in ("https", "http") and parsed.hostname and not parsed.username)
                    except ValueError:
                        raise Problem(400, INVALID)
        for key, ids in state["manual"].items():
            cid, _, start = key.partition("@")
            check(cid in self.companies and isinstance(ids, list))
            c = self.companies[cid]
            n = (day(start) - day(c["start"])).days
            check(n >= 0 and n % c["days"] == 0, BAD_DATE)
            check(all(isinstance(f, str) and f in self.faces and self.faces[f][0]["company"] == cid for f in ids))
            # Owner approval belongs to each physical face. A linked transaction
            # must have approval for both, even if the default is independent.
            self.manual[key] = set(ids)
        if previous:
            for fid in previous.referenced:
                check(self.pairs.get(fid) == previous.pairs.get(fid) and
                      (fid not in previous.forced_links or
                       self.double_faces.get(fid) == previous.double_faces.get(fid)),
                      "لا يمكن تعديل ربط الوجهين بعد استخدام اللوحة في عرض أو حجز.")

        # Holds and confirmations both exclude competing bookings. Only confirmations
        # remove a face from customer choices. These indexes never enter saved data.
        offers = records(state.get("offers"))
        reserved = {}
        for booking in records(state.get("bookings")).values():
            strings(booking, "name", "client", "offer")
            mode = pair_mode(booking)
            duration = booking.get("durationMode", "cycles")
            check(duration in ("cycles", "days", "pending"))
            was_pending = previous and booking["id"] in previous.pending_bookings
            if duration == "pending":
                self.pending_bookings.add(booking["id"])
            elif was_pending:
                check(duration == "days", NEED_DAYS)
            self.booking_modes[booking["id"]] = mode
            if previous and booking["id"] in previous.booking_modes:
                check(mode == previous.booking_modes[booking["id"]],
                      "لا يمكن تغيير ربط الوجهين بعد حفظ الحجز.", 409)
            elif previous and booking.get("offer") in offers:
                check(mode == pair_mode(offers[booking["offer"]]), "يجب أن يطابق ربط الوجهين العرض الأصلي.")
            client = client_key(booking.get("client", ""))
            check(isinstance(booking.get("items"), list))
            check(duration == "cycles" or booking["items"])
            groups = {}
            for item in booking["items"]:
                self.period(item, mode, duration)
                strings(item, "photo", "date")
                if was_pending and duration != "pending":
                    check(item.get("status") == "confirmed", NEED_DAYS)
                if item.get("date"):
                    check(day(item["date"]) <= dt.datetime.now(DAMASCUS).date(), "تاريخ التركيب لا يمكن أن يكون مستقبلياً.")
                check(item.get("status") in ("hold", "confirmed"))
                face, start, end = item["face"], item["start"], item["end"]
                key = (booking["id"], face, start, end)
                image(("booking",) + key, item.get("photo"))
                if previous:
                    old = previous.prior_items.get(key, {})
                    board, physical_face = self.faces[face]
                    if board.get("out") or physical_face.get("out"):
                        check(all(not item.get(k) or item[k] == old.get(k) for k in ("photo", "date")),
                              NO_INSTALL, 409)
                    if not old or (item["status"] == "confirmed" and old["status"] == "hold"):
                        importing = item["status"] == "confirmed" and board["id"] in maintenance_imports
                        check(self.allowed(item, mode, importing=importing), BUSY, 409)
                self.prior_items[key] = item
                # A hold without dates excludes every other reservation on this face.
                # Keep the actual empty dates in the state and in the prior-item key.
                span = (dt.date.min.isoformat(), dt.date.max.isoformat()) if duration == "pending" else (start, end)
                reserved.setdefault(face, []).append(span)
                if item["status"] == "confirmed":
                    self.confirmed.setdefault(face, []).append((start, end, client))
                groups.setdefault((start, end, item["status"]), set()).add(face)
            for group in groups.values():
                self.require_pairs(group, mode)
        for intervals in reserved.values():
            intervals.sort()
            check(all(x[1] < y[0] for x, y in zip(intervals, intervals[1:])), "يوجد حجز متداخل لنفس الوجه ضمن الفترة.", 409)

        for offer in offers.values():
            strings(offer, "name", "client", "token", "submitted")
            check("durationMode" not in offer)
            mode = pair_mode(offer)
            token = offer.get("token", "")
            check(re.fullmatch(r"[a-f0-9]{64}", token) and token not in self.offers)
            fields, items = offer.get("fields"), offer.get("items")
            check(type(offer.get("closed", False)) is bool)
            check(type(offer.get("flatList", False)) is bool)
            check(isinstance(fields, list) and all(isinstance(f, str) and f in FIELDS for f in fields))
            check(isinstance(items, list) and items)
            selected = offer.get("selected", [])
            selected_indices(selected, len(items))
            prior = previous.offers.get(token) if previous else None
            previous_items = prior["items"] if prior else []
            appending = prior and len(items) > len(previous_items)
            changing_mode = prior and pair_mode(prior) != mode
            if changing_mode:
                check(not prior.get("closed") and not offer.get("closed") and not prior.get("submitted"),
                      "يمكن تغيير ربط الوجهين فقط قبل إرسال الزبون اختياراته وإغلاق العرض.", 409)
                check(len(items) == len(previous_items), STALE, 409)
            boundary = offer.get("extendFrom")
            if boundary is not None:
                check(type(boundary) is int and 0 < boundary < len(items))
                check(offer.get("submitted") and selected and max(selected) < boundary)
            if prior and submitted_token != token:
                # A staff edit may add a new round, but must never replace the customer's answer.
                check(offer.get("submitted", "") == prior.get("submitted", "") and
                      selected == prior.get("selected", []), STALE, 409)
                expected = prior.get("extendFrom")
                if appending:
                    check(not prior.get("closed") and not offer.get("closed"), CLOSED, 409)
                    if prior.get("submitted") and expected is None:
                        expected = len(previous_items)
                check(boundary == expected, STALE, 409)
            issued = {(t["face"], t["start"], t["end"]) for t in previous_items}
            preserve = changing_mode or appending or (prior and prior.get("submitted"))
            if preserve:
                check(len(items) >= len(previous_items), STALE, 409)
            seen = set()
            for idx, item in enumerate(items):
                self.period(item, mode)
                key = (item["face"], item["start"], item["end"])
                check(key not in seen, "الوجه موجود مسبقاً في العرض لهذه الفترة.")
                seen.add(key)
                # Keep old rows and their serial numbers when availability changes.
                if preserve and idx < len(previous_items):
                    old = previous_items[idx]
                    check(key == (old["face"], old["start"], old["end"]), STALE, 409)
                if previous and (key not in issued or (changing_mode and self.pair(item['face'], mode))):
                    check(self.available(item, mode), BUSY, 409)
            if "emptyPeriods" in offer:
                self.empty_periods[token] = self.validate_empty_periods(offer)
            groups = {}
            for idx, item in enumerate(items):
                pair = self.pair(item["face"], mode)
                if pair:
                    key = (pair, item["start"], item["end"])
                    groups.setdefault(key, []).append(idx)
            index = list(range(len(items)))
            for (pair, start, end), indices in groups.items():
                check(len(indices) == 2 and indices[1] == indices[0] + 1
                      and {items[i]["face"] for i in indices} == pair, PAIR)
                index[indices[1]] = indices[0]
            self.group_indices[token] = index
            if boundary is not None:
                check(index[boundary] == boundary, PAIR)
            self.require_selection(token, selected)
            self.offers[token] = offer

        # Price copies are private, independent of their source offer and its lifetime.
        # They may refer to faces that were later booked or taken out of service.
        for quote in records(state["quotes"]).values():
            self.validate_quote(quote)

    def validate_quote(self, quote):
        strings(quote, "client", "offerId", "createdAt", "updatedAt")
        check("durationMode" not in quote)
        mode = pair_mode(quote)
        check(type(quote.get("flatList", False)) is bool)
        fields = quote.get("fields")
        check(isinstance(fields, list) and all(isinstance(f, str) and f in FIELDS for f in fields))
        items = quote.get("items")
        check(isinstance(items, list) and items)
        groups = {}
        for item in items:
            self.period(item, mode)
            faces = groups.setdefault((item["start"], item["end"]), set())
            check(item["face"] not in faces, UNIQUE)
            faces.add(item["face"])
        for faces in groups.values():
            self.require_pairs(faces, mode)
        if "emptyPeriods" in quote:
            self.validate_empty_periods(quote)

        pricing = quote.get("pricing")
        check(isinstance(pricing, dict))
        if quote.get("total") is not None:
            money(quote["total"])
        for kind in ("rent", "print"):
            money(pricing.get(kind + "Cut", 0))
            rates = pricing.get(kind)
            check(isinstance(rates, list))
            seen = set()
            for rate in rates:
                check(isinstance(rate, dict))
                strings(rate, "company", "size")
                money(rate.get("unit"))
                if kind == "rent":
                    check(rate.get("company"))
                elif rate.get("copies") is not None:
                    check(type(rate["copies"]) is int and 0 <= rate["copies"] <= 99999)
                key = (rate.get("company") if kind == "rent" else None, rate.get("size"))
                check(key not in seen, UNIQUE)
                seen.add(key)

    def validate_empty_periods(self, offer):
        """Validate schedule columns without creating selectable items or reservations."""
        periods = offer["emptyPeriods"]
        check(isinstance(periods, list))
        if not periods:
            return []
        occupied = {}
        for item in offer["items"]:
            cid = self.faces[item["face"]][0]["company"]
            occupied.setdefault(cid, set()).add((item["start"], item["end"]))
        starts, ranges = {}, set()
        for p in periods:
            check(isinstance(p, dict))
            strings(p, "company", "start", "end")
            cid = p.get("company")
            check(cid in occupied)
            c = self.companies[cid]
            start, end = day(p.get("start")), day(p.get("end"))
            delta = (start - day(c["start"])).days
            check(delta >= 0 and delta % c["days"] == 0 and (end - start).days + 1 == c["days"], BAD_DATE)
            starts.setdefault(cid, set()).add(p["start"])
            ranges.add((p["start"], p["end"]))
        for cid, intervals in occupied.items():
            # Different owners may use identical dates. Keep just the populated column.
            ranges.difference_update(intervals)
            if cid in starts:
                # An older item may cover several consecutive cycles.
                dates = sorted(starts[cid])
                for start, end in intervals:
                    idx = bisect_left(dates, start)
                    check(idx == len(dates) or dates[idx] > end, BAD_DATE)
        return [" – ".join("/".join(d.split("-")[::-1]) for d in pair) for pair in sorted(ranges)]

    def pair(self, fid, mode):
        if mode == "separate":
            return None
        return (self.double_faces if mode == "together" else self.pairs).get(fid)

    def require_pairs(self, faces, mode):
        for fid in faces:
            pair = self.pair(fid, mode)
            check(not pair or pair.issubset(faces), PAIR)

    def require_selection(self, token, selected):
        choices = set(selected)
        for idx, first in enumerate(self.group_indices[token]):
            check((idx in choices) == (first in choices), PAIR)

    def period(self, item, mode, duration="cycles"):
        check(isinstance(item, dict) and "pairMode" not in item and "durationMode" not in item)
        strings(item, "face", "start", "end")
        check(item.get("face") in self.faces, "يوجد وجه مرتبط بعرض أو حجز. لا يمكن حذفه.")
        self.referenced.add(item["face"])
        if mode == "together":
            self.forced_links.add(item["face"])
        c = self.companies[self.faces[item["face"]][0]["company"]]
        if duration == "pending":
            check(c["auto"] and item.get("status") == "hold" and item.get("start") == item.get("end") == ""
                  and not item.get("photo") and not item.get("date"), PENDING)
            return
        message = BAD_DAYS if duration == "days" else BAD_DATE
        start, end = day(item.get("start"), message), day(item.get("end"), message)
        delta = (start - day(c["start"])).days
        check(delta >= 0 and start <= end, message)
        if duration == "cycles":
            check(delta % c["days"] == 0 and ((end - start).days + 1) % c["days"] == 0, BAD_DATE)

    def allowed(self, item, mode="default", *, importing=False):
        board = self.faces[item["face"]][0]
        members = self.pair(item["face"], mode) or (item["face"],)
        if (board.get("out") and not importing) or any(self.faces[f][1].get("out") for f in members):
            return False
        c = self.companies[board["company"]]
        if c["auto"]:
            return True
        start, end = day(item["start"]), day(item["end"])
        # Manual approvals use the supplier's cycle start, even for a single day mid-cycle.
        offset = (start - day(c["start"])).days % c["days"]
        for n in range(-offset, (end - start).days + 1, c["days"]):
            key = c["id"] + "@" + (start + dt.timedelta(days=n)).isoformat()
            if not all(f in self.manual.get(key, ()) for f in members):
                return False
        return True

    def confirmation_note(self, item, client="", mode="default"):
        # A linked offer must reflect independent bookings on either physical face.
        note = ""
        for fid in self.pair(item["face"], mode) or (item["face"],):
            for start, end, booked_by in self.confirmed.get(fid, ()):
                if item["start"] <= end and item["end"] >= start:
                    if not client or client != booked_by:
                        return OTHER_CLIENT
                    note = CONFIRMED
        return note

    def available(self, item, mode="default"):
        """Eligibility to offer a face or submit a choice, independent of holds."""
        return not self.confirmation_note(item, mode=mode) and self.allowed(item, mode)

    def offer(self, token):
        offer = self.offers.get(token)
        check(offer is not None, NOT_FOUND, 404)
        check(not offer.get("closed"), CLOSED, 410)
        return offer

    def public_data(self, token):
        o = self.offer(token)
        mode = pair_mode(o)
        fields = o["fields"]
        client = client_key(o.get("client", ""))
        # The customer matrix groups a recurring face without sharing its private ID.
        # Pair selection is still governed by the period-specific group index.
        empty = self.empty_periods.get(token, []) if "period" in fields else []
        show_plan = "period" in fields and (bool(empty) or len({(t["start"], t["end"]) for t in o["items"]}) > 1)
        plan_rows = {}
        result = {"name": "", "client": o.get("client", ""), "fields": fields,
                  "submitted": o.get("submitted", ""), "selected": o.get("selected", []), "items": []}
        # An older offer without a stored layout gets the same period
        # columns as the staff preview. Explicit opt-outs stay per offer.
        if o.get("flatList", show_plan):
            result["flatList"] = True
        if empty:
            result["emptyPeriods"] = empty
        if o.get("extendFrom") is not None:
            result["extendFrom"] = o["extendFrom"]
        for i, item in enumerate(o["items"]):
            board, face = self.faces[item["face"]]
            note = self.confirmation_note(item, client, mode)
            row = {"idx": i, "available": not note and self.allowed(item, mode),
                   "paired": bool(self.pair(item["face"], mode)),
                   "group": self.group_indices[token][i]}
            if show_plan:
                row["planRow"] = plan_rows.setdefault(item["face"], len(plan_rows))
            if note:
                row["availabilityNote"] = note
            for key in fields:
                if key == "note":
                    row[key] = board.get("publicNote", "")
                elif key == "image":
                    row[key] = f"/api/o/{token}/image/{i}" if face.get("image") else ""
                elif key == "period":
                    row[key] = item["start"] + " – " + item["end"]
                elif key in ("label", "video"):
                    row[key] = face.get(key, "")
                elif key == "address":
                    row[key] = face.get(key) or board.get(key, "")
                elif key in ("code", "gov", "area", "size", "light"):
                    row[key] = board.get(key, "")
            result["items"].append(row)
        return result

    def public_image(self, token, idx):
        o = self.offer(token)
        check("image" in o["fields"] and 0 <= idx < len(o["items"]), NOT_FOUND, 404)
        path = self.faces[o["items"][idx]["face"]][1].get("image")
        check(path, NOT_FOUND, 404)
        return path[7:]


class Store:
    """One SQLite transaction per edit. UI revision and offer submissions share the same lock."""
    def __init__(self, action):
        self.cache = None
        self.lock = RLock()
        # Only an authenticated first visit may initialize the private database.
        # SQLite also enforces no-create on subsequent and customer requests.
        file = Path("mosh.sqlite3")
        if file.is_symlink():
            raise OSError()
        if action != "state" and not file.is_file():
            raise Problem(404, NOT_FOUND)
        mode = "rwc" if action == "state" else "rw" if action in ("save", "submit", "upload") else "ro"
        self.db = sqlite3.connect("file:mosh.sqlite3?mode=" + mode, uri=True, timeout=12, isolation_level=None)
        if action == "state":
            with self.transaction():
                self.db.execute("CREATE TABLE IF NOT EXISTS app (id INTEGER PRIMARY KEY CHECK(id=1), rev INTEGER NOT NULL, state BLOB NOT NULL)")
                self.db.execute("CREATE TABLE IF NOT EXISTS media (id TEXT PRIMARY KEY, jpg BLOB NOT NULL)")
                if self.db.execute("SELECT 1 FROM app WHERE id=1").fetchone() is None:
                    company = {"id": "mu", "name": "ميديا أب", "auto": True, "start": "2027-01-01", "days": 14}
                    data = {"companies": [company], "boards": [], "offers": [], "bookings": [],
                            "manual": {}, "prefs": {}, "quotes": []}
                    Snapshot(data)
                    self.db.execute("INSERT INTO app VALUES(1,0,?)", (encode(data),))

    @contextmanager
    def transaction(self):
        with self.lock:
            self.db.execute("BEGIN IMMEDIATE")
            try:
                yield
                self.db.commit()
            except BaseException:
                self.cache = None
                self.db.rollback()
                raise

    def revision(self):
        with self.lock:
            return self.db.execute("SELECT rev FROM app WHERE id=1").fetchone()[0]

    def snapshot(self):
        with self.lock:
            if self.cache is None or self.cache.data["revision"] != self.revision():
                rev, raw = self.db.execute("SELECT rev,state FROM app WHERE id=1").fetchone()
                self.cache = Snapshot({**decode(raw), "revision": rev})
            return self.cache

    def _save(self, state, revision, previous, submitted_token=None):
        data = {k: state.get(k) for k in STATE_KEYS}
        if "quotes" not in state:
            data["quotes"] = previous.data["quotes"]
        media_ids = {i[0] for i in self.db.execute("SELECT id FROM media")}
        snap = Snapshot({**data, "revision": revision + 1},
                        previous, media_ids, submitted_token)
        body = encode(data)
        check(len(body) <= MAX_STATE, "حجم البيانات أكبر من الحد المسموح.", 413)
        self.db.execute("UPDATE app SET rev=?,state=? WHERE id=1", (revision + 1, body))
        if submitted_token is None:
            # Only deleted rows can retire a photo. Keep other owners' copies
            # and uploads still waiting for their first state save.
            removed = {path for owner, path in previous.image_refs.items()
                       if path and owner not in snap.image_refs}
            if removed:
                removed.difference_update(snap.image_refs.values())
                self.db.executemany("DELETE FROM media WHERE id=?", ((path[7:],) for path in removed))
        self.cache = snap
        return {"revision": revision + 1}

    def replace(self, data):
        with self.transaction():
            old = self.snapshot()
            rev = data.get("revision")
            check(type(rev) is int and rev == old.data["revision"], STALE, 409)
            return self._save(data, rev, old)

    def submit(self, token, selected, item_count=None):
        with self.transaction():
            old = self.snapshot()
            offer = old.offer(token)
            boundary = offer.get("extendFrom")
            check(not offer.get("submitted") or boundary is not None,
                  "استلمنا الاختيارات مسبقاً. تواصل مع موش لتعديلها.", 409)
            if item_count is not None:
                check(type(item_count) is int)
                check(item_count == len(offer["items"]), STALE, 409)
            selected_indices(selected, len(offer["items"]))
            check(selected, "حدّد وجهاً واحداً على الأقل.")
            if boundary is not None:
                check(min(selected) >= boundary, "يمكنك الاختيار من اللوحات المضافة فقط.", 409)
            old.require_selection(token, selected)
            mode = pair_mode(offer)
            check(all(old.available(offer["items"][i], mode) for i in selected), BUSY, 409)
            saved = offer["selected"] if boundary is not None else []
            changed = {**offer, "selected": sorted(saved + selected),
                       "submitted": dt.datetime.now(dt.timezone.utc).isoformat(timespec="milliseconds").replace("+00:00", "Z")}
            changed.pop("extendFrom", None)
            state = {**old.data, "offers": [changed if o["token"] == token else o for o in old.data["offers"]]}
            self._save(state, old.data["revision"], old, submitted_token=token)
            return {"ok": True}

    def add_media(self, jpg):
        check(4 < len(jpg) <= MAX_IMAGE and jpg.startswith(b"\xff\xd8\xff") and jpg.endswith(b"\xff\xd9"),
              "اختر صورة JPEG سليمة بحجم لا يتجاوز 10 ميغابايت.")
        mid = secrets.token_hex(24)
        with self.transaction():
            self.db.execute("INSERT INTO media VALUES(?,?)", (mid, jpg))
        return {"url": "/media/" + mid}

    def media(self, mid):
        with self.lock:
            row = self.db.execute("SELECT jpg FROM media WHERE id=?", (mid,)).fetchone()
            check(row, NOT_FOUND, 404)
            return row[0]


def dispatch():
    # Token and index use one bounded ASCII header. The remaining bytes are
    # untouched so JSON empty objects and JPEG data survive the round trip.
    action, = sys.argv[1:]
    if action == "ready":
        # No inventory creation or reads. Exercise the actual interpreter and SQLite.
        with sqlite3.connect(":memory:") as test:
            test.execute("CREATE TABLE check_storage (revision INTEGER)")
        return {"ready": True}
    check(action in ("state", "revision", "save", "upload", "image", "offer", "submit", "offer-image"))
    header = sys.stdin.buffer.readline(80)
    match = re.fullmatch(rb"([a-f0-9]{0,64}):([0-9]{1,7})\n", header)
    check(match)
    token, index = match[1].decode("ascii"), int(match[2])
    public = action in ("offer", "submit", "offer-image")
    check(len(token) == (64 if public else 48 if action == "image" else 0))
    check(action == "offer-image" or index == 0)
    limit = {"save": MAX_STATE, "upload": MAX_IMAGE, "submit": 256 * 1024}.get(action, 0)
    body = sys.stdin.buffer.read(limit + 1)
    check(len(body) <= limit, "حجم الطلب كبير جداً.", 413)
    store = Store(action)
    try:
        if action == "state":
            return store.snapshot().data
        if action == "revision":
            return {"revision": store.revision()}
        if action == "save":
            return store.replace(decode(body))
        if action == "upload":
            return store.add_media(body)
        if action == "image":
            return store.media(token)
        if action == "offer":
            return store.snapshot().public_data(token)
        if action == "offer-image":
            return store.media(store.snapshot().public_image(token, index))
        data = decode(body)
        check(type(data.get("itemCount")) is int)
        return store.submit(token, data.get("selected"), data["itemCount"])
    finally:
        store.db.close()


def main():
    os.umask(0o077)
    try:
        value = dispatch()
        body = value if isinstance(value, bytes) else encode(value)
        status = 200
    except Problem as exc:
        status, body = exc.status, encode({"error": str(exc), "message": str(exc)})
    except (OverflowError, UnicodeError, KeyError, TypeError, IndexError, ValueError, RecursionError):
        status, body = 400, encode({"error": INVALID, "message": INVALID})
    except Exception:
        status, body = 503, b"{}"
    sys.stdout.buffer.write(f"{status}\n".encode("ascii"))
    sys.stdout.buffer.write(body)


if __name__ == "__main__":
    main()
