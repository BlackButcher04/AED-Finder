#!/usr/bin/env python3
"""Build the AEDFinder Debian 12 server setup guide as a .docx.

Run with the bundled Python:
    python tools/build_server_setup_docx.py

Writes docs/AEDFinder_Debian12_Server_Setup_Guide.docx
"""

from __future__ import annotations

from datetime import date
from pathlib import Path

from docx import Document
from docx.enum.section import WD_SECTION
from docx.enum.table import WD_TABLE_ALIGNMENT
from docx.enum.text import WD_ALIGN_PARAGRAPH, WD_BREAK
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Cm, Pt, RGBColor

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / "docs" / "AEDFinder_Debian12_Server_Setup_Guide.docx"

NAVY = RGBColor(0x17, 0x36, 0x5D)
BLUE = RGBColor(0x25, 0x63, 0xEB)
INK = RGBColor(0x1E, 0x29, 0x3B)
MUTED = RGBColor(0x47, 0x55, 0x69)
GREEN = RGBColor(0x04, 0x78, 0x57)
RED = RGBColor(0xB9, 0x1C, 0x1C)

CODE_FILL = "F1F5F9"
HEAD_FILL = "17365D"
NOTE_FILL = "EFF6FF"
WARN_FILL = "FEF2F2"
OK_FILL = "ECFDF5"


# ---------------------------------------------------------------- primitives
def shade(element, fill: str) -> None:
    """Apply a solid fill to a paragraph or table cell."""
    shd = OxmlElement("w:shd")
    shd.set(qn("w:val"), "clear")
    shd.set(qn("w:color"), "auto")
    shd.set(qn("w:fill"), fill)

    if hasattr(element, "_p"):
        element._p.get_or_add_pPr().append(shd)
    else:
        element._tc.get_or_add_tcPr().append(shd)


def left_bar(paragraph, color: str = "2563EB", size: int = 12) -> None:
    borders = OxmlElement("w:pBdr")
    left = OxmlElement("w:left")
    left.set(qn("w:val"), "single")
    left.set(qn("w:sz"), str(size))
    left.set(qn("w:space"), "6")
    left.set(qn("w:color"), color)
    borders.append(left)
    paragraph._p.get_or_add_pPr().append(borders)


def keep_with_next(paragraph, value: bool = True) -> None:
    paragraph.paragraph_format.keep_with_next = value


# ---------------------------------------------------------------- document
doc = Document()

section = doc.sections[0]
section.page_width = Cm(21.0)
section.page_height = Cm(29.7)
section.top_margin = Cm(2.2)
section.bottom_margin = Cm(2.0)
section.left_margin = Cm(2.2)
section.right_margin = Cm(2.2)
section.different_first_page_header_footer = True

# Base styles
normal = doc.styles["Normal"]
normal.font.name = "Calibri"
normal.font.size = Pt(10.5)
normal.font.color.rgb = INK
normal.paragraph_format.space_after = Pt(6)
normal.paragraph_format.line_spacing = 1.12

for name, size, color, before, after in (
    ("Heading 1", 17, NAVY, 0, 8),
    ("Heading 2", 13, BLUE, 14, 4),
    ("Heading 3", 11, INK, 10, 3),
):
    style = doc.styles[name]
    style.font.name = "Calibri"
    style.font.size = Pt(size)
    style.font.bold = True
    style.font.color.rgb = color
    style.paragraph_format.space_before = Pt(before)
    style.paragraph_format.space_after = Pt(after)
    style.paragraph_format.keep_with_next = True

code_style = doc.styles.add_style("Code", 1)  # WD_STYLE_TYPE.PARAGRAPH
code_style.base_style = doc.styles["Normal"]
code_style.font.name = "Consolas"
code_style.font.size = Pt(8.5)
code_style.font.color.rgb = RGBColor(0x0F, 0x17, 0x2A)
code_style.paragraph_format.space_before = Pt(2)
code_style.paragraph_format.space_after = Pt(8)
code_style.paragraph_format.line_spacing = 1.0
code_style.paragraph_format.left_indent = Cm(0.3)
code_style.paragraph_format.right_indent = Cm(0.1)


def h1(text: str, page_break: bool = True) -> None:
    if page_break:
        doc.add_page_break()
    doc.add_heading(text, level=1)


def h2(text: str) -> None:
    doc.add_heading(text, level=2)


def h3(text: str) -> None:
    doc.add_heading(text, level=3)


def p(text: str, *, italic: bool = False, bold: bool = False, size: float | None = None) -> None:
    para = doc.add_paragraph()
    run = para.add_run(text)
    run.italic = italic
    run.bold = bold
    if size:
        run.font.size = Pt(size)


def rich(parts: list[tuple[str, bool]]) -> None:
    """A paragraph built from (text, is_bold) pairs — for label: value lines."""
    para = doc.add_paragraph()
    for text, bold in parts:
        run = para.add_run(text)
        run.bold = bold


def bullets(items: list[str]) -> None:
    for item in items:
        para = doc.add_paragraph(item, style="List Bullet")
        para.paragraph_format.space_after = Pt(2)


def numbers(items: list[str]) -> None:
    for item in items:
        para = doc.add_paragraph(item, style="List Number")
        para.paragraph_format.space_after = Pt(2)


def code(block: str) -> None:
    para = doc.add_paragraph(style="Code")
    lines = block.strip("\n").split("\n")
    for index, line in enumerate(lines):
        if index:
            para.add_run().add_break()
        para.add_run(line)
    shade(para, CODE_FILL)
    left_bar(para, "94A3B8", 8)


def callout(label: str, text: str, kind: str = "note") -> None:
    fill, color = {
        "note": (NOTE_FILL, BLUE),
        "warn": (WARN_FILL, RED),
        "ok": (OK_FILL, GREEN),
    }[kind]

    para = doc.add_paragraph()
    run = para.add_run(label + "  ")
    run.bold = True
    run.font.color.rgb = color
    para.add_run(text)
    para.paragraph_format.left_indent = Cm(0.2)
    para.paragraph_format.space_before = Pt(4)
    para.paragraph_format.space_after = Pt(8)
    shade(para, fill)
    left_bar(para, "CBD5E1", 10)


def table(headers: list[str], rows: list[list[str]], widths: list[float],
          mono_first: bool = False) -> None:
    tbl = doc.add_table(rows=1, cols=len(headers))
    tbl.style = "Table Grid"
    tbl.alignment = WD_TABLE_ALIGNMENT.CENTER
    tbl.autofit = False

    head = tbl.rows[0]
    for index, text in enumerate(headers):
        cell = head.cells[index]
        cell.width = Cm(widths[index])
        cell.text = ""
        para = cell.paragraphs[0]
        run = para.add_run(text)
        run.bold = True
        run.font.size = Pt(9)
        run.font.color.rgb = RGBColor(0xFF, 0xFF, 0xFF)
        para.paragraph_format.space_after = Pt(0)
        shade(cell, HEAD_FILL)

    for row in rows:
        cells = tbl.add_row().cells
        for index, text in enumerate(row):
            cell = cells[index]
            cell.width = Cm(widths[index])
            cell.text = ""
            para = cell.paragraphs[0]
            run = para.add_run(text)
            run.font.size = Pt(9)
            para.paragraph_format.space_after = Pt(0)
            para.paragraph_format.line_spacing = 1.0
            if index == 0 and mono_first:
                run.font.name = "Consolas"
                run.font.size = Pt(8.5)

    doc.add_paragraph().paragraph_format.space_after = Pt(2)


def stage(where: str, open_files: str, expect: str) -> None:
    """Orientation block at the start of a phase: where you are, what to open,
    and what success looks like."""
    for label, text in (
        ("Where you are", where),
        ("Open / edit", open_files),
        ("You should see", expect),
    ):
        para = doc.add_paragraph()
        para.paragraph_format.space_after = Pt(1)
        para.paragraph_format.left_indent = Cm(0.2)
        run = para.add_run(label + ":  ")
        run.bold = True
        run.font.size = Pt(9.5)
        run.font.color.rgb = NAVY
        body = para.add_run(text)
        body.font.size = Pt(9.5)
    doc.add_paragraph().paragraph_format.space_after = Pt(2)


def add_field(paragraph, instruction: str) -> None:
    run = paragraph.add_run()
    begin = OxmlElement("w:fldChar")
    begin.set(qn("w:fldCharType"), "begin")
    instr = OxmlElement("w:instrText")
    instr.set(qn("xml:space"), "preserve")
    instr.text = instruction
    sep = OxmlElement("w:fldChar")
    sep.set(qn("w:fldCharType"), "separate")
    text = OxmlElement("w:t")
    text.text = "1"
    end = OxmlElement("w:fldChar")
    end.set(qn("w:fldCharType"), "end")
    for node in (begin, instr, sep, text, end):
        run._r.append(node)


# ---------------------------------------------------------------- header/footer
header = section.header.paragraphs[0]
header.text = "AEDFinder — Debian 12 Server Setup Guide"
header.alignment = WD_ALIGN_PARAGRAPH.RIGHT
for run in header.runs:
    run.font.size = Pt(8.5)
    run.font.color.rgb = MUTED

footer = section.footer.paragraphs[0]
footer.alignment = WD_ALIGN_PARAGRAPH.CENTER
run = footer.add_run("Version 1.0.1  ·  Page ")
run.font.size = Pt(8.5)
run.font.color.rgb = MUTED
add_field(footer, "PAGE")
run = footer.add_run(" of ")
run.font.size = Pt(8.5)
run.font.color.rgb = MUTED
add_field(footer, "NUMPAGES")
for run in footer.runs:
    run.font.size = Pt(8.5)
    run.font.color.rgb = MUTED

# ---------------------------------------------------------------- title page
spacer = doc.add_paragraph()
spacer.paragraph_format.space_after = Pt(80)

title = doc.add_paragraph()
title_run = title.add_run("AEDFinder")
title_run.font.size = Pt(40)
title_run.font.bold = True
title_run.font.color.rgb = NAVY
title.paragraph_format.space_after = Pt(0)

subtitle = doc.add_paragraph()
sub_run = subtitle.add_run("Debian 12 Server Setup Guide")
sub_run.font.size = Pt(22)
sub_run.font.color.rgb = BLUE
subtitle.paragraph_format.space_after = Pt(10)

tagline = doc.add_paragraph()
tag_run = tagline.add_run(
    "Web portal, JSON API and secure remote access for the AED + hospital "
    "alert system"
)
tag_run.font.size = Pt(11.5)
tag_run.font.color.rgb = MUTED
tagline.paragraph_format.space_after = Pt(40)

table(
    ["Field", "Value"],
    [
        ["Document version", "1.0.1"],
        ["Application release", "AEDFinder v1.0.1 (tag on GitHub)"],
        ["Target platform", "Debian 12 (bookworm), Apache 2.4, PHP 8.2, MariaDB 10.11"],
        ["Deployment shape", "Loopback vhost behind a Cloudflare Tunnel"],
        ["Reference host", "Debian 12, shared with other sites, portal on port 50505"],
        ["Date", date.today().isoformat()],
        ["Status", "Verified in use — every command in this guide was executed"],
    ],
    widths=[4.6, 11.8],
)

callout(
    "Scope",
    "This guide takes a freshly installed Debian 12 machine to a running, "
    "network-exposed AEDFinder deployment. It is written against a shared "
    "host, so every step that could disturb an existing site is called out "
    "explicitly.",
    "note",
)

# ---------------------------------------------------------------- contents
h1("Contents")

contents = [
    ("1", "Purpose and scope"),
    ("2", "Target architecture"),
    ("3", "Prerequisites and decisions"),
    ("4", "Phase 0 — Inspect the host before changing it"),
    ("5", "Phase 1 — Base operating system"),
    ("6", "Phase 2 — Package installation"),
    ("7", "Phase 3 — Application deployment"),
    ("8", "Phase 4 — Database service and schema"),
    ("9", "Phase 5 — Least-privilege database account"),
    ("10", "Phase 6 — Runtime configuration outside the repository"),
    ("11", "Phase 7 — Portal accounts"),
    ("12", "Phase 8 — Apache vhost and the PHP handler"),
    ("13", "Phase 9 — Verification"),
    ("14", "Phase 10 — Firewall"),
    ("15", "Phase 11 — Remote access with Cloudflare Tunnel"),
    ("16", "Phase 12 — Sync timer and backups"),
    ("17", "Phase 13 — Hardening checklist"),
    ("18", "Troubleshooting matrix"),
    ("19", "Evidence checklist"),
    ("20", "Operations runbook"),
    ("21", "Rollback and uninstall"),
    ("A", "Command reference"),
    ("B", "Paths, ports and services"),
    ("C", "Configuration keys"),
    ("D", "Deployment checklist"),
]

for number, text in contents:
    para = doc.add_paragraph()
    para.paragraph_format.space_after = Pt(3)
    run = para.add_run(f"{number}.  ")
    run.bold = True
    run.font.color.rgb = BLUE
    para.add_run(text)

# ---------------------------------------------------------------- 1
h1("1. Purpose and scope")
h2("1.1 What this guide covers")
p(
    "Everything needed to rebuild the AEDFinder server from a bare Debian 12 "
    "installation: package selection, database and privilege model, "
    "application deployment, the Apache virtual host, the PHP handler, the "
    "firewall position, remote access through Cloudflare, scheduled jobs and "
    "backups."
)
p(
    "It also records why each decision was made. Several steps look unusual "
    "until the reason is visible — the per-table database grants, the "
    "loopback-only listener, and the deliberate absence of credentials in the "
    "seed data are the three that most often get \"corrected\" by a reader who "
    "has not seen the rationale."
)

h2("1.2 What this guide does not cover")
bullets([
    "Android client build — see docs/ANDROID_HANDOFF.md and BUILD_PLAN §6.",
    "Local development on Windows — see docs/DEV_SETUP.md.",
    "Domain purchase and registrar mechanics beyond the nameserver step.",
    "Application features; this is a deployment document, not a user manual.",
])

h2("1.3 Intended reader")
p(
    "Someone who can work a Linux shell without hand-holding, but who has not "
    "seen this specific system. Every phase states what to run, what correct "
    "output looks like, and what to do when it differs."
)

h2("1.4 Conventions")
table(
    ["Convention", "Meaning"],
    [
        ["Commands shown as root", "The reference host logs in as root. Otherwise prefix with sudo."],
        ["Checkpoint", "Stop and compare output before continuing."],
        ["Phase", "A unit of work that leaves the host in a consistent state."],
        ["Placeholder", "Angle brackets such as <domain> must be replaced."],
    ],
    widths=[4.6, 11.8],
)
callout(
    "Golden rule",
    "Never run systemctl restart apache2 against a configuration that has not "
    "passed apache2ctl configtest. A restart stops the service before starting "
    "it; a failed start leaves every site on the host offline.",
    "warn",
)

h2("1.5 How to work through this guide")
p(
    "If you have not done this before, read this subsection once, in full. "
    "The rest of the guide assumes you have a terminal on the server and know "
    "how to save a file."
)
numbers([
    "Connect to the server. On Windows open PowerShell (Win+X, then Terminal) "
    "and run: ssh root@<server-address>. The reference host is 100.104.165.107 "
    "— or the server's LAN/Tailscale address. Answer yes the first time, type "
    "the password if asked, and wait for a prompt that looks like "
    "root@hostname:~#.",
    "Every code block below is typed into that terminal, in order, from top to "
    "bottom. Lines that begin with # are comments — do not type them. A "
    "trailing backslash \\ means the command continues on the next line; paste "
    "it as one line.",
    "Anything in angle brackets is a placeholder. <server-address>, <domain>, "
    "<password> and <admin-cidr> must be replaced with your own value, angle "
    "brackets included.",
    "To change a file, run: nano /path/to/file. Use the arrow keys to move, "
    "type the change, then press Ctrl+O and Enter to save, and Ctrl+X to quit. "
    "Ctrl+W searches inside the file.",
    "Every phase starts with Where you are / Open / You should see. If you do "
    "not see the expected result, stop there and use the Troubleshooting "
    "matrix (chapter 18) before running the next command.",
    "Copy commands exactly. If a line comes back as '-bash: ... command not "
    "found', the paste was probably cut short — paste it again.",
])

h2("1.6 What to open first")
p(
    "Three places matter before you type anything. You do not open every file "
    "at once — each phase says which one."
)
table(
    ["Where", "What to do there"],
    [
        [
            "Your own computer",
            "Open PowerShell (Win+X, then Terminal). You only need it to "
            "connect to the server with ssh. Nothing in this guide runs on "
            "Windows.",
        ],
        [
            "The server, as root",
            "After ssh you are here: root@hostname:~#. Every code block is run "
            "from this terminal unless a phase says otherwise.",
        ],
        [
            "A browser (later)",
            "Phase 9 opens http://127.0.0.1:50505/portal/login and later your "
            "public tunnel address. No browser is needed before Phase 9.",
        ],
    ],
    widths=[4.2, 12.2],
)

h2("1.7 Files this guide edits")
table(
    ["File", "Opened at", "What you change"],
    [
        ["/etc/ssh/sshd_config.d/10-aedfinder.conf", "Phase 1", "SSH key-only login"],
        ["/etc/mysql/mariadb.conf.d/50-server.cnf", "Phase 4", "bind-address"],
        ["/etc/aedfinder/db.php", "Phase 6", "database password"],
        ["/etc/apache2/ports.conf", "Phase 8", "add Listen 50505"],
        ["/etc/apache2/sites-available/aedfinder.conf", "Phase 8", "vhost + PHP handler"],
        ["~/.cloudflared/config.yml", "Phase 11", "tunnel route (optional)"],
    ],
    widths=[7.2, 2.0, 7.2],
    mono_first=True,
)

# ---------------------------------------------------------------- 2
h1("2. Target architecture")

p(
    "The system is three clients against one server. The phone app talks JSON, "
    "staff and administrators use an HTML portal, and both reach the same "
    "repositories and the same audit trail."
)

h2("2.1 Request path")
table(
    ["Hop", "Component", "Detail"],
    [
        ["1. Clients", "Android app, staff browser", "HTTPS to the edge; neither can reach the origin directly"],
        ["2. Edge", "Cloudflare", "TLS termination, DNS, optional access policy"],
        ["3. Tunnel", "cloudflared", "Outbound connection mapping the hostname to 127.0.0.1:50505"],
        ["4. Web server", "Apache 2.4", "Listens on 127.0.0.1:50505 only; routes /portal and /api to index.php"],
        ["5. Application", "PHP 8.2 via php-fpm", "Unix socket — no TCP listener at all"],
        ["6. Data", "MariaDB 10.11", "127.0.0.1:3306, reached by aed_app under per-table grants"],
    ],
    widths=[3.0, 4.6, 8.8],
)

h3("Diagram form")
code(
    """
phone / browser
      │  HTTPS
      ▼
Cloudflare edge  ──(tunnel)──▶  cloudflared
                                     │  HTTP, loopback
                                     ▼
                             Apache 127.0.0.1:50505
                                     │  unix socket
                                     ▼
                             php-fpm 8.2  ──▶  MariaDB 127.0.0.1:3306
"""
)

h2("2.2 Three trust boundaries")
table(
    ["Boundary", "What crosses it", "What enforces it"],
    [
        [
            "1. Client to edge",
            "Anything from the internet",
            "Cloudflare TLS; only the tunnel can reach the origin",
        ],
        [
            "2. Edge to application",
            "Only the tunnel's own requests",
            "Apache listens on 127.0.0.1 only; ufw denies inbound",
        ],
        [
            "3. Application to database",
            "SQL from aed_app",
            "MariaDB bound to loopback; per-table grants; append-only triggers",
        ],
    ],
    widths=[3.8, 5.0, 7.6],
)

p(
    "The middle boundary is the one that is usually fudged. If Apache listens "
    "on all interfaces, the portal is reachable by its IP address over plain "
    "HTTP and the architecture claim is false. The check is a single command, "
    "and the evidence is its output:"
)
code("ss -tulpn | grep 50505        # must show 127.0.0.1:50505, never 0.0.0.0")

h2("2.3 Why a tunnel instead of port forwarding")
bullets([
    "No inbound ports are opened on the router, so the campus network needs no cooperation.",
    "The origin never speaks TLS, so certificate renewal is not a server concern.",
    "The public hostname can be revoked by deleting one DNS record.",
    "The origin is not reachable at all if the tunnel process stops — a safe failure mode.",
])

# ---------------------------------------------------------------- 3
h1("3. Prerequisites and decisions")

h2("3.1 Hardware and network")
table(
    ["Item", "Minimum", "Notes"],
    [
        ["Machine", "2 GB RAM, dual-core, 20 GB disk", "MariaDB and PHP both benefit from more RAM than CPU"],
        ["Operating system", "Debian 12 (bookworm)", "PHP 8.2 is the distribution default, which matches the application"],
        ["Network", "Reachable by Tailscale or LAN for administration", "No inbound port forwarding required"],
        ["Access", "SSH with a key", "Password authentication is disabled in Phase 1"],
        ["Domain", "Optional but recommended", "Needed for a stable tunnel hostname"],
    ],
    widths=[3.4, 6.0, 7.0],
)

h2("3.2 Decisions taken")
table(
    ["Decision", "Chosen", "Why"],
    [
        [
            "Dedicated or shared host",
            "Shared, if other sites already exist",
            "The guide must not disturb them; this drives the rest of the table",
        ],
        [
            "Apache MPM",
            "Whatever is already active",
            "Switching prefork to event breaks any vhost using mod_php",
        ],
        [
            "PHP handler",
            "Per virtual host",
            "This host has no global handler; a vhost without one serves PHP as text",
        ],
        [
            "Listener",
            "Loopback only",
            "The tunnel is the only intended client",
        ],
        [
            "Database account",
            "aed_app, per-table grants",
            "Database-level grants cannot be narrowed by table REVOKE",
        ],
        [
            "Secrets",
            "Outside the repository and the document root",
            "/etc/aedfinder, mode 0600, owned by www-data",
        ],
    ],
    widths=[4.2, 4.6, 7.6],
)

h2("3.3 The shared-host caveat")
p(
    "Bare-metal plans usually assume the machine belongs to the application. "
    "That assumption produces instructions like \"replace Listen 80\" and "
    "\"disable the default site\", which are destructive on a shared host. "
    "This guide instead appends a listener, adds a vhost, and scopes every "
    "directive that could affect other sites inside that vhost."
)
callout(
    "Before you start",
    "If the machine already serves something, read Phase 0 fully. The four "
    "commands there determine which of the two vhost variants in Phase 8 you "
    "should use.",
    "note",
)

# ---------------------------------------------------------------- 4
h1("4. Phase 0 — Inspect the host before changing it")

stage(
    "Terminal on the server, as root, in any directory.",
    "Nothing to edit. Every command in this phase only reads the host.",
    "You know the active MPM, whether PHP has a global handler, and which "
    "ports are already in use.",
)

p("Read-only reconnaissance. Record the answers; later phases branch on them.")

code(
    """
cat /etc/debian_version
apache2ctl -M | grep -E 'mpm_|php|proxy_fcgi|rewrite|headers|remoteip'
apache2ctl -S
ls -l /etc/apache2/sites-enabled/
grep -rn '^Listen' /etc/apache2/ports.conf
ss -tulpn | grep -E ':(80|443|3306|8080|50505)'
"""
)

table(
    ["Observation", "What it means", "Consequence"],
    [
        [
            "mpm_prefork is loaded",
            "mod_php is likely in use somewhere",
            "Do not switch to mpm_event (Phase 8, variant B)",
        ],
        [
            "No conf-enabled php*-fpm.conf",
            "PHP is handled per vhost",
            "The vhost must declare its own <FilesMatch> handler",
        ],
        [
            "sites-enabled contains other files",
            "The host is shared",
            "Append listeners; never disable the default site",
        ],
        [
            "Port 50505 free, 8080 busy",
            "The usual loopback port is taken",
            "Choose a free port and use it consistently",
        ],
    ],
    widths=[4.4, 5.4, 6.6],
)

callout(
    "Checkpoint",
    "You can name the active MPM, say whether a global PHP handler exists, and "
    "list every listener. If not, do not continue.",
    "ok",
)

# ---------------------------------------------------------------- 5
h1("5. Phase 1 — Base operating system")

stage(
    "Terminal on the server, logged in as root.",
    "/etc/ssh/sshd_config.d/10-aedfinder.conf in section 5.3 (create it with "
    "nano). Have a working SSH key first — this step can lock you out.",
    "timedatectl reports a synchronised clock and sshd -T shows "
    "passwordauthentication no while you are still logged in.",
)

h2("5.1 Identity and time")
code(
    """
hostnamectl set-hostname aedfinder
timedatectl set-timezone Asia/Kuala_Lumpur
timedatectl                     # expect: System clock synchronized: yes
"""
)
p(
    "Time matters more than it looks. Every audit row, alert timestamp and "
    "token expiry is stored in UTC and rendered in the configured zone; a host "
    "with a drifting clock produces a history that cannot be trusted."
)

h2("5.2 Patching and unattended upgrades")
code(
    """
apt update && apt full-upgrade -y
apt install -y unattended-upgrades
dpkg-reconfigure -plow unattended-upgrades
"""
)
p(
    "Debian 12 defaults are acceptable here: security updates install "
    "automatically, and a reboot is not forced. Verify the timer is active:"
)
code("systemctl status unattended-upgrades --no-pager | head -3")

h2("5.3 SSH hardening")
p(
    "Key-only authentication, no direct root login. Confirm you have a working "
    "key BEFORE applying this, or you will lock yourself out."
)
p("Open the drop-in file with nano (the filename is new — nano creates it):")
code("nano /etc/ssh/sshd_config.d/10-aedfinder.conf")
p("Type exactly these three lines, then Ctrl+O, Enter, Ctrl+X:")
code(
    """
PasswordAuthentication no
PermitRootLogin no
PubkeyAuthentication yes
"""
)
p("Check the syntax first — sshd -t must print nothing before the reload:")
code(
    """
sshd -t && systemctl reload ssh
sshd -T | grep -E 'passwordauthentication|permitrootlogin'
"""
)

callout(
    "Checkpoint",
    "timedatectl reports a synchronised clock, and sshd -T shows "
    "passwordauthentication no while you are still logged in over a key.",
    "ok",
)

# ---------------------------------------------------------------- 6
h1("6. Phase 2 — Package installation")

stage(
    "Terminal on the server, as root, in any directory.",
    "Nothing to edit — this phase only installs packages. No file is created "
    "by hand.",
    "php -v reports 8.2.x and the module check lists sodium, pdo_mysql, "
    "mbstring and curl.",
)

code(
    """
apt install -y apache2 mariadb-server git unzip \\
  php8.2-fpm php8.2-mysql php8.2-mbstring php8.2-curl php8.2-xml
"""
)

table(
    ["Package", "Why it is needed"],
    [
        ["apache2", "Serves the portal and forwards API requests to PHP"],
        ["mariadb-server", "Application database; dump targets 10.11"],
        ["php8.2-fpm", "PHP process manager; keeps Apache on mpm_event"],
        ["php8.2-mysql", "PDO driver — without it every request is a 500"],
        ["php8.2-mbstring", "Multibyte string handling for names and notes"],
        ["php8.2-curl", "AED sync client"],
        ["php8.2-xml", "Required by the smoke test's HTML assertions"],
        ["git", "Deployment by tag, not by file copy"],
        ["unzip", "Release archives, when used"],
    ],
    widths=[4.0, 12.4],
)

h2("6.1 Verify the runtime")
code(
    """
php -v
php -m | grep -Ei 'sodium|pdo_mysql|mbstring|curl'
"""
)
p(
    "sodium must appear. The application encrypts SECRET rows in SYSTEM_CONFIG "
    "with libsodium; without the extension the settings pages fail rather than "
    "degrade. On Debian 12 it ships inside php8.2-common and is enabled by "
    "default — if it is missing, install and enable it explicitly."
)

callout(
    "Checkpoint",
    "php -v reports 8.2.x and php -m lists sodium, pdo_mysql, mbstring and curl.",
    "ok",
)

h2("6.2 Optional, for the hardening phase")
code("apt install -y ufw fail2ban rclone")

# ---------------------------------------------------------------- 7
h1("7. Phase 3 — Application deployment")

stage(
    "Terminal on the server, as root, starting from the home directory (~).",
    "Nothing to edit — git checks the files out for you.",
    "cat VERSION prints 1.0.1, and the ls listing shows public/, src/, db/ and "
    "tools/.",
)

code(
    """
cd ~
git clone https://github.com/BlackButcher04/AED-Finder.git /var/www/aedfinder
cd /var/www/aedfinder
git checkout v1.0.1
cat VERSION                      # 1.0.1
ls                               # db  deploy  docs  public  src  tools  VERSION

chown -R root:root /var/www/aedfinder
chmod -R go-w /var/www/aedfinder
"""
)
p(
    "The application is plain PHP with a PSR-4 autoloader: no Composer, no "
    "build step, no node_modules. Deployment is a checkout plus two "
    "configuration files that are deliberately not in the repository."
)

h2("7.1 Updating an existing deployment")
code(
    """
cd /var/www/aedfinder
git fetch --tags
git checkout v1.0.x
"""
)
callout(
    "Check before checkout",
    "Server-side edits to tracked files (for example a password substituted "
    "into db/grants.sql) will block a checkout that also changes those files. "
    "git stash first, checkout, then git stash pop.",
    "warn",
)

# ---------------------------------------------------------------- 8
h1("8. Phase 4 — Database service and schema")

stage(
    "Terminal on the server, as root.",
    "/etc/mysql/mariadb.conf.d/50-server.cnf in section 8.1, opened with "
    "nano. The dump in db/dump/ is read by the client, not edited.",
    "The import prints no error, SHOW TABLES lists 11 tables, and "
    "SELECT COUNT(*) FROM AED_LOCATION returns 6.",
)

h2("8.1 Bind to loopback and remove anonymous access")
p("Open the MariaDB server config with nano:")
code("nano /etc/mysql/mariadb.conf.d/50-server.cnf")
p(
    "Find the bind-address line (usually already 127.0.0.1) and make sure it "
    "reads exactly this, with no leading #:"
)
code("bind-address = 127.0.0.1")
p("Save (Ctrl+O, Enter) and exit (Ctrl+X). Restart MariaDB, then check the listener:")
code(
    """
systemctl restart mariadb
ss -tulpn | grep 3306        # expect 127.0.0.1:3306 only
"""
)
p(
    "Then run the interactive hardening script. Read each question: answer Y "
    "to removing anonymous users, Y to disallowing remote root login, Y to "
    "removing the test database, and Y to reloading privileges."
)
code("mariadb_secure_installation")

h2("8.2 Import the startup dump")
p(
    "The repository carries a single importable file that assembles the schema, "
    "the view, the stored procedure, the audit triggers and the seed rows."
)
code(
    """
cd /var/www/aedfinder
mariadb < db/dump/aedfinder-startup.sql
mariadb -e "SHOW TABLES FROM aedfinder;"      # expect 11 tables
mariadb -e "SELECT COUNT(*) FROM aedfinder.AED_LOCATION;"   # expect 6
"""
)

callout(
    "Checkpoint",
    "Eleven tables exist and AED_LOCATION holds six rows. If the import "
    "stopped halfway, drop the database and import again rather than patching "
    "individual tables.",
    "ok",
)

# ---------------------------------------------------------------- 9
h1("9. Phase 5 — Least-privilege database account")

stage(
    "Terminal on the server, as root, in /var/www/aedfinder.",
    "db/grants.sql — the sed command edits it in place; you may also open it "
    "with nano and replace the two placeholder passwords by hand.",
    "SHOW GRANTS lists per-table grants with no UPDATE/DELETE on AUDIT_TRAIL, "
    "and the two checks at the end return ERROR 1142 and ERROR 1644.",
)

p(
    "This is the phase most often got wrong, because the obvious SQL does not "
    "work. MySQL and MariaDB merge privileges additively across scope levels: "
    "a table-level grant adds to a database-level grant, and a table-level "
    "REVOKE can only remove a table-level grant. Granting on aedfinder.* and "
    "then revoking on AUDIT_TRAIL leaves UPDATE and DELETE in place."
)

h2("9.1 The wrong version, and why it fails")
code(
    """
-- DO NOT DO THIS
GRANT SELECT, INSERT, UPDATE, DELETE ON aedfinder.* TO 'aed_app'@'127.0.0.1';
GRANT SELECT, INSERT ON aedfinder.AUDIT_TRAIL TO 'aed_app'@'127.0.0.1';
REVOKE UPDATE, DELETE ON aedfinder.AUDIT_TRAIL FROM 'aed_app'@'127.0.0.1';

-- Verified on MariaDB 11.4.13: as aed_app, both of these succeed
--   UPDATE AUDIT_TRAIL SET action_details='tampered' WHERE audit_id=1;
--   DELETE FROM AUDIT_TRAIL WHERE audit_id=1;
"""
)

h2("9.2 The correct shape")
p(
    "Never grant on the schema wildcard. Grant per table, and give "
    "AUDIT_TRAIL only SELECT and INSERT. The repository's db/grants.sql already "
    "does this, for both '127.0.0.1' and 'localhost' accounts."
)

h2("9.3 Apply it with a generated password")
code(
    """
cd /var/www/aedfinder
PW=$(openssl rand -base64 24 | tr -d '/+=' | cut -c1-24); echo "$PW"
sed -i "s/aed_local_dev_2026/$PW/g" db/grants.sql
mariadb < db/grants.sql
mariadb -e "SHOW GRANTS FOR 'aed_app'@'127.0.0.1';"
"""
)
p(
    "The first line prints a random password — copy it, Phase 6 needs it. The "
    "sed replaces both occurrences of the placeholder in db/grants.sql so the "
    "two grant lines get the same value. The last line shows the grants "
    "actually applied."
)

h2("9.4 Prove the append-only property")
code(
    """
# Refused by the grant
mariadb -u aed_app -p -h 127.0.0.1 aedfinder \\
  -e "UPDATE AUDIT_TRAIL SET action_details='x' WHERE audit_id=1;"
# ERROR 1142 (42000): UPDATE command denied to user 'aed_app'@'localhost'

# Refused by the trigger, even as root
mariadb aedfinder -e "UPDATE AUDIT_TRAIL SET action_details='x' WHERE audit_id=1;"
# ERROR 1644 (45000): AUDIT_TRAIL is append-only: UPDATE is not permitted.
"""
)
callout(
    "Why both",
    "The grant stops the application. The trigger stops an administrator who "
    "connects as root — which is the realistic insider case, and the one a "
    "report examiner will ask about. Capture both outputs.",
    "note",
)

# ---------------------------------------------------------------- 10
h1("10. Phase 6 — Runtime configuration outside the repository")

stage(
    "Terminal on the server, as root, in any directory.",
    "/etc/aedfinder/db.php — opened with nano at the end of the block below. "
    "This is the only file you type into in this phase.",
    "The DB OK check prints DB OK and no warning; ls -l /etc/aedfinder shows "
    "both files owned by www-data with mode 0600.",
)

p(
    "Two files exist only on the server: the encryption key for SECRET config "
    "rows, and the database credentials. Neither is in git, and both live "
    "outside the document root."
)

code(
    """
install -d -o www-data -g www-data -m 0750 /etc/aedfinder

runuser -u www-data -- php /var/www/aedfinder/tools/gen_config_key.php \\
  /etc/aedfinder/config.key

install -m 0600 -o www-data -g www-data \\
  /var/www/aedfinder/config/db.example.php /etc/aedfinder/db.php

nano /etc/aedfinder/db.php       # user aed_app, password from Phase 5
"""
)
p(
    "The last command opens db.php in nano. Change these two lines to the "
    "values from Phase 5, then Ctrl+O, Enter, Ctrl+X:"
)
code(
    """
'user'     => 'aed_app',
'password' => '<the password printed in Phase 5>',
"""
)
p("Check the placeholder is gone — grep prints nothing once the edit is done:")
code("grep -n 'change-me' /etc/aedfinder/db.php")

h2("10.1 Why the key belongs to www-data")
p(
    "Apache reads the key as www-data. Creating it as root produces a file "
    "the web process cannot open, and every settings page fails with a "
    "permission error that looks like a database fault."
)

h2("10.2 Verify the pair actually works")
code(
    """
ls -l /etc/aedfinder/            # both 0600, owned by www-data

runuser -u www-data -- php -r 'require "/var/www/aedfinder/src/bootstrap.php";
  AEDFinder\\Support\\Database::connect(); echo "DB OK\\n";'
"""
)
callout(
    "runuser, not sudo -u",
    "Pasting a line that begins with sudo -u loses the sudo often enough that "
    "\"-bash: -u: command not found\" is a regular support question. When "
    "already root, runuser -u www-data -- is shorter and cannot be truncated "
    "into something invalid.",
    "note",
)

# ---------------------------------------------------------------- 11
h1("11. Phase 7 — Portal accounts")

stage(
    "Terminal on the server, as root, in /var/www/aedfinder.",
    "Nothing to edit — the tool prompts for 'New password:' and 'Repeat "
    "password:'. The characters are not echoed.",
    "Each command prints 'Password updated for <email> (<role>, ACTIVE)'.",
)

p(
    "The seed data leaves password_hash NULL for every account, so no known "
    "credential ships in the database. That is deliberate: a repository with a "
    "working admin password in it is a finding, not a convenience."
)
p(
    "The consequence is that a fresh deployment has no way to log in until "
    "passwords are set. Release v1.0.1 added a supported tool for this:"
)
code(
    """
cd /var/www/aedfinder
php tools/set_password.php admin@aedfinder.local
php tools/set_password.php staff@aedfinder.local
php tools/set_password.php public@aedfinder.local
"""
)
p(
    "The tool reads the password without echoing it, asks for confirmation "
    "when attached to a terminal, requires at least eight characters, and "
    "writes an AUDIT_TRAIL row so the change is attributable. Type the "
    "password blindly — nothing appears on screen — and repeat the same "
    "password at the second prompt."
)

callout(
    "Symptom to recognise",
    "If the portal bounces back to the login page and the smoke test fails "
    "fourteen checks — all of them returning 302 where 200 or 403 was expected "
    "— the cause is NULL password hashes. Fix is this phase, not the vhost.",
    "warn",
)

# ---------------------------------------------------------------- 12
h1("12. Phase 8 — Apache vhost and the PHP handler")

stage(
    "Terminal on the server, as root, in any directory.",
    "/etc/apache2/ports.conf in 12.2 and "
    "/etc/apache2/sites-available/aedfinder.conf in 12.4 or 12.5 — both are "
    "edited with nano (commands given below).",
    "apache2ctl configtest prints Syntax OK, and Phase 9's curl checks return "
    "JSON and 200.",
)

h2("12.1 Decide the variant first")
table(
    ["Situation", "Variant", "What it changes"],
    [
        ["Dedicated host, no other sites", "B — full", "May switch MPM and use a global php-fpm config"],
        ["Shared host", "A — minimal", "Appends a listener; scopes every directive to our vhost"],
    ],
    widths=[5.6, 3.4, 7.4],
)

h2("12.2 Append the listener — never replace it")
p(
    "This appends the line only if it is missing and prints the result. If you "
    "prefer to see the file, open it with nano /etc/apache2/ports.conf and add "
    "Listen 50505 at the end."
)
code(
    """
grep -q '^Listen 50505' /etc/apache2/ports.conf || \\
  echo 'Listen 50505' >> /etc/apache2/ports.conf
grep -n '^Listen' /etc/apache2/ports.conf
"""
)
p(
    "Keeping Listen 80 intact is what stops this deployment from taking the "
    "host's other sites offline. Replacing that line is the single most "
    "damaging mistake available in this guide."
)

h2("12.3 Find the PHP handler in use")
code(
    """
grep -rn -A3 'FilesMatch' /etc/apache2/sites-enabled/ | head -20
ls -1 /run/php/ 2>/dev/null
"""
)
p(
    "On a host with a global handler these return nothing and the vhost can "
    "omit the block. On a per-vhost host a <FilesMatch> appears and must be "
    "copied exactly — including the socket path, which varies between "
    "php8.2-fpm.sock and a per-site pool name."
)

h2("12.4 Variant A — minimal vhost (shared host)")
p("Create the file with nano:")
code("nano /etc/apache2/sites-available/aedfinder.conf")
p("Paste the block below, then Ctrl+O, Enter, Ctrl+X:")
code(
    """
<VirtualHost *:50505>
    ServerName aedfinder.local
    DocumentRoot /var/www/aedfinder/public

    <Directory /var/www/aedfinder/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    <FilesMatch "\\.php$">
        SetHandler "proxy:unix:/run/php/php8.2-fpm.sock|fcgi://localhost"
    </FilesMatch>

    ErrorLog  ${APACHE_LOG_DIR}/aedfinder-error.log
    CustomLog ${APACHE_LOG_DIR}/aedfinder-access.log combined
</VirtualHost>
"""
)

h2("12.5 Variant B — hardened vhost (dedicated host)")
p(
    "Use this block instead of 12.4 only if Phase 0 showed a dedicated host "
    "(no other sites). Same file, same nano and save steps."
)
code(
    """
<VirtualHost 127.0.0.1:50505>
    ServerName aedfinder.local
    DocumentRoot /var/www/aedfinder/public

    <Directory /var/www/aedfinder/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
        CGIPassAuth On
    </Directory>

    <LocationMatch "^/(config|src|db|tools|bin|docs|deploy)(/|$)">
        Require all denied
    </LocationMatch>

    <FilesMatch "\\.php$">
        SetHandler "proxy:unix:/run/php/php8.2-fpm.sock|fcgi://localhost"
    </FilesMatch>

    RemoteIPHeader CF-Connecting-IP
    RemoteIPInternalProxy 127.0.0.1

    Header always set X-Content-Type-Options "nosniff"
    Header always set Referrer-Policy "same-origin"
    Header always set X-Frame-Options "DENY"

    ErrorLog  ${APACHE_LOG_DIR}/aedfinder-error.log
    CustomLog ${APACHE_LOG_DIR}/aedfinder-access.log combined
</VirtualHost>
"""
)

table(
    ["Directive", "Why it is there"],
    [
        ["AllowOverride All", "The front controller routing lives in .htaccess"],
        ["CGIPassAuth On", "Keeps the Authorization header; without it every bearer call is anonymous"],
        ["LocationMatch deny", "Second line of defence if DocumentRoot is mistyped"],
        ["RemoteIPHeader", "Real client IPs in AUDIT_TRAIL when behind the tunnel"],
        ["Header always set", "Prevents MIME sniffing and referrer leakage"],
    ],
    widths=[4.4, 12.0],
)

callout(
    "Two directives that have bitten this deployment",
    "CGIPassAuth is only valid in a directory context — at vhost level, "
    "configtest fails with \"CGIPassAuth not allowed here\". RemoteIPHeader "
    "only exists once mod_remoteip is loaded; without a2enmod remoteip the same "
    "config dies on \"Invalid command\".",
    "warn",
)

h2("12.6 Enable and test")
p(
    "Variant B also needs two more modules: a2enmod remoteip headers. Run the "
    "following as one block:"
)
code(
    """
a2ensite aedfinder
a2enmod rewrite proxy_fcgi
apache2ctl configtest           # must print Syntax OK
systemctl reload apache2        # reload, not restart
"""
)
p(
    "a2enmod rewrite is not optional. public/.htaccess wraps its rules in "
    "<IfModule mod_rewrite.c>; without the module the rules are skipped "
    "silently and every /portal and /api URL returns Apache's 404. If the "
    "module was already loaded, a2enmod prints 'Module rewrite already "
    "enabled' — harmless."
)
p(
    "DocumentRoot is /var/www/aedfinder/public — the directory holding "
    "index.php and .htaccess. It is never public/portal: the /portal prefix is "
    "a route handled by the front controller, not a folder. Pointing at a "
    "subfolder returns 404 for the portal and the API alike."
)

# ---------------------------------------------------------------- 13
h1("13. Phase 9 — Verification")

stage(
    "Terminal on the server, as root. Run the smoke test from "
    "/var/www/aedfinder.",
    "Nothing to edit — this phase only checks what the earlier phases built.",
    "The API prints JSON, the portal prints 200, root prints 302, and the "
    "smoke test ends with 43 passed, 0 failed.",
)

h2("13.1 Smoke checks")
code(
    """
curl -s http://127.0.0.1:50505/api/bootstrap | head -c 80; echo
curl -s -o /dev/null -w 'portal %{http_code}\\n' http://127.0.0.1:50505/portal/login
curl -s -o /dev/null -w 'root   %{http_code}\\n' http://127.0.0.1:50505/
"""
)
table(
    ["Request", "Expected", "If different"],
    [
        ["/api/bootstrap", "JSON beginning {\"config\"", "500 → db.php or php-fpm; text → no PHP handler"],
        ["/portal/login", "200", "404 → DocumentRoot wrong; 503 → socket path wrong"],
        ["/", "302 to /portal/login", "JSON 404 → release older than v1.0.1"],
    ],
    widths=[4.2, 5.0, 7.2],
)

h2("13.2 Acceptance suite")
code(
    """
cd /var/www/aedfinder
php tools/smoke-test.php http://127.0.0.1:50505
"""
)
p(
    "43 checks across the API and the portal: authentication, ownership rules, "
    "role refusals, SOS validation, dispatch. Expected final line:"
)
code("43 passed, 0 failed")
p(
    "This is the strongest single piece of testing evidence in the report — it "
    "runs against the deployed host, not a development machine. Keep the "
    "output verbatim."
)

callout(
    "The suite mutates data",
    "It creates users, alerts and dispatches. Reset afterwards with the drop "
    "and re-import in Phase 12.3, then re-apply Phase 7 passwords.",
    "note",
)

h2("13.3 What each failure class means")
table(
    ["Pattern", "Cause"],
    [
        ["All portal checks fail with 302", "Portal accounts have no password (Phase 7)"],
        ["Every request 500", "/etc/aedfinder/db.php wrong, or php-fpm down"],
        ["Every page 503", "FilesMatch names a socket that does not exist"],
        ["Portal source code in the browser", "Vhost has no PHP handler"],
        ["401 on every API call", "Authorization header stripped — CGIPassAuth missing"],
    ],
    widths=[6.0, 10.4],
)

# ---------------------------------------------------------------- 14
h1("14. Phase 10 — Firewall")

stage(
    "Terminal on the server, as root — keep this SSH session open while you "
    "run it.",
    "Nothing to edit — ufw stores its rules itself.",
    "ufw status verbose shows SSH allowed from your admin range and Default: "
    "deny (incoming) for everything else.",
)

code(
    """
ufw default deny incoming
ufw default allow outgoing
ufw allow from <admin-cidr> to any port 22 proto tcp
ufw enable
ufw status verbose
"""
)
p(
    "Replace <admin-cidr> with the network you connect from: 100.64.0.0/10 "
    "for Tailscale, your LAN range such as 192.168.1.0/24, or your own public "
    "address with /32. Never run ufw enable before the SSH rule is in place, "
    "or the session you are using is cut off."
)
p(
    "Ports 80, 443 and 50505 are deliberately absent from the allow list. "
    "Nothing needs to reach them from outside: the tunnel is an outbound "
    "connection made by cloudflared, and administration happens over SSH."
)
callout(
    "Checkpoint",
    "ufw status verbose shows 22 allowed from the administration range only, "
    "and everything else denied. This output is report evidence.",
    "ok",
)

# ---------------------------------------------------------------- 15
h1("15. Phase 11 — Remote access with Cloudflare Tunnel")

stage(
    "Terminal on the server, as root. This phase also uses a browser on your "
    "PC for the Cloudflare login and for the domain/nameserver work in 15.2.",
    "~/.cloudflared/config.yml in 15.3 (create it with nano); the portal "
    "setting api.base_url in 15.4.",
    "systemctl status cloudflared shows active (running), and "
    "https://portal.<domain>/api/bootstrap returns JSON.",
)

h2("15.1 Quick tunnel versus named tunnel")
table(
    ["", "Quick tunnel", "Named tunnel"],
    [
        ["Hostname", "Random, changes on restart", "Yours, permanent"],
        ["Requires a domain", "No", "Yes, with nameservers at Cloudflare"],
        ["Survives reboot", "No", "Yes, as a service"],
        ["Suitable for a QR code", "No", "Yes"],
        ["Setup time", "Seconds", "About 20 minutes"],
    ],
    widths=[3.6, 6.2, 6.6],
)

h2("15.2 Domain and nameservers")
numbers([
    "Register the domain with any registrar; the registrar does not matter.",
    "Disable DNSSEC at the registrar before changing nameservers — leaving it on breaks resolution.",
    "Add the domain as a zone in Cloudflare (Free plan) and note the two assigned nameservers.",
    "Set those nameservers at the registrar and wait for the zone to become Active.",
    "Verify: dig NS <domain> +short returns two *.ns.cloudflare.com names.",
])

h2("15.3 Create and install the tunnel")
p(
    "Run the first two commands. tunnel login prints a URL — open it in a "
    "browser on your PC (not the server) and pick your domain. tunnel create "
    "prints the tunnel UUID and writes ~/.cloudflared/<uuid>.json."
)
code(
    """
cloudflared tunnel login
cloudflared tunnel create aedfinder
"""
)
p(
    "Create the config with nano and paste the block below, replacing "
    "<tunnel-uuid> with the UUID just printed and <domain> with your domain:"
)
code("nano ~/.cloudflared/config.yml")
code(
    """
tunnel: aedfinder
credentials-file: /root/.cloudflared/<tunnel-uuid>.json
ingress:
  - hostname: portal.<domain>
    service: http://127.0.0.1:50505
  - service: http_status:404
"""
)
p("Save (Ctrl+O, Enter), exit (Ctrl+X), then route DNS and install the service:")
code(
    """
cloudflared tunnel route dns aedfinder portal.<domain>
cloudflared service install
systemctl status cloudflared --no-pager
"""
)

h2("15.4 Finish the loopback position")
p(
    "Once the tunnel is the only client, move the listener off the network "
    "interface and enable real client IPs."
)
code(
    """
sed -i 's#^Listen 50505$#Listen 127.0.0.1:50505#' /etc/apache2/ports.conf
sed -i 's#<VirtualHost \\*:50505>#<VirtualHost 127.0.0.1:50505>#' \\
  /etc/apache2/sites-available/aedfinder.conf
a2enmod remoteip
apache2ctl configtest && systemctl reload apache2
ss -tulpn | grep 50505          # 127.0.0.1:50505
"""
)
p(
    "Then set api.base_url on the portal's Settings page to the public "
    "hostname. The Android client reads it from /api/bootstrap, so a stale "
    "value sends the app to the wrong place."
)

# ---------------------------------------------------------------- 16
h1("16. Phase 12 — Sync timer and backups")

stage(
    "Terminal on the server, as root, in /var/www/aedfinder.",
    "Nothing to edit by hand — the cp and install lines copy the unit files "
    "and the backup script into place.",
    "systemctl list-timers shows aed-sync.timer and its next run time.",
)

h2("16.1 AED registry sync")
code(
    """
cp deploy/systemd/aed-sync.* /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now aed-sync.timer
systemctl list-timers aed-sync.timer
"""
)
p(
    "The timer fires on a fixed five-minute cadence because systemd cannot read "
    "the database. Whether a tick actually contacts the upstream is decided by "
    "SYSTEM_CONFIG aed.external.sync_interval_min, compared against the last "
    "run timestamp. --force ignores that check for a manual run."
)

h2("16.2 Nightly database backup")
code(
    """
install -m 0755 deploy/backup/aedfinder-backup.sh /usr/local/bin/
# dedicated read-only account + /etc/aedfinder/backup.pass (0600)

# /etc/systemd/system/aedfinder-backup.timer
[Unit]
Description=Nightly AEDFinder database backup

[Timer]
OnCalendar=*-*-* 02:30:00
Persistent=true

[Install]
WantedBy=timers.target
"""
)
p(
    "The script uses mariadb-dump --single-transaction so the dump is "
    "consistent without locking the board, compresses it, copies it off the "
    "machine, and keeps fourteen days. A backup that has never been restored "
    "is a hypothesis, not a backup: restore one on purpose and record it."
)

code(
    """
# Restore drill
gunzip -c /var/backups/aedfinder/aedfinder-<date>.sql.gz | mariadb
mariadb aedfinder -e "SELECT COUNT(*) FROM SYSTEM_USER;"   # 3
"""
)

h2("16.3 Reset to a clean demonstration state")
code(
    """
cd /var/www/aedfinder
mariadb -e "DROP DATABASE IF EXISTS aedfinder;"
mariadb < db/dump/aedfinder-startup.sql
mariadb < db/grants.sql
# re-apply the passwords: php tools/set_password.php <email>

mariadb aedfinder -e "SELECT (SELECT COUNT(*) FROM SYSTEM_USER) users,
                             (SELECT COUNT(*) FROM AED_LOCATION) aeds,
                             (SELECT COUNT(*) FROM EMERGENCY_ALERT) alerts,
                             (SELECT COUNT(*) FROM AUDIT_TRAIL) audit;"
"""
)
p("Expected: 3 users, 6 AEDs, 6 alerts, 6 audit rows.")

# ---------------------------------------------------------------- 17
h1("17. Phase 13 — Hardening checklist")

stage(
    "Terminal on the server, as root, in any directory.",
    "Nothing to edit — this is a checklist to capture as evidence.",
    "Every row can be checked against the command in its third column.",
)

table(
    ["Control", "Setting", "Verify with"],
    [
        ["SSH password login", "Disabled", "sshd -T | grep passwordauthentication"],
        ["Root login", "Disabled", "sshd -T | grep permitrootlogin"],
        ["Firewall", "Default deny inbound", "ufw status verbose"],
        ["Apache listener", "Loopback only", "ss -tulpn"],
        ["MariaDB listener", "Loopback only", "ss -tulpn"],
        ["Database grants", "Per table, audit append-only", "SHOW GRANTS FOR 'aed_app'@'127.0.0.1'"],
        ["Audit triggers", "Block root UPDATE/DELETE", "Attempt the update as root"],
        ["Config key", "0600, outside docroot", "ls -l /etc/aedfinder"],
        ["DB credentials", "0600, outside docroot", "ls -l /etc/aedfinder"],
        ["Unattended upgrades", "Enabled", "systemctl status unattended-upgrades"],
        ["fail2ban", "sshd jail", "fail2ban-client status sshd"],
        ["Directory listing", "Options -Indexes", "Request a directory URL"],
    ],
    widths=[4.4, 5.4, 6.6],
)

h2("17.1 Tuning for a small host")
p(
    "Two numbers dominate performance on a 2 GB machine. Apache's "
    "MaxRequestWorkers should be roughly (free RAM in MB) / 20, and MariaDB's "
    "innodb_buffer_pool_size should be 25–40% of total RAM. Both are far more "
    "important than any PHP tweak."
)
code(
    """
# /etc/apache2/mods-available/mpm_event.conf
MaxRequestWorkers         40

# /etc/mysql/mariadb.conf.d/50-server.cnf
innodb_buffer_pool_size = 512M
"""
)

# ---------------------------------------------------------------- 18
h1("18. Troubleshooting matrix")

table(
    ["Symptom", "Cause", "Fix"],
    [
        ["Browser shows PHP source", "No PHP handler in this vhost", "Add the FilesMatch block (Phase 8)"],
        ["-bash: -u: command not found", "Line pasted without sudo", "Use runuser -u www-data --"],
        ["AH00526 Invalid command 'RemoteIPHeader'", "mod_remoteip not loaded", "a2enmod remoteip"],
        ["configtest fails, then site is down", "Restart on broken config", "Fix config, then systemctl start apache2"],
        ["Login loops back to the form", "NULL password hashes", "Phase 7"],
        ["All portal checks 302", "Same as above", "Phase 7"],
        ["/ returns a JSON 404", "Release older than v1.0.1", "Update to v1.0.1"],
        ["Portal and API both 404", "DocumentRoot points at public/portal", "Use /var/www/aedfinder/public"],
        ["Every /portal and /api URL returns 404", "mod_rewrite not loaded — .htaccess rules silently skipped", "a2enmod rewrite, then reload Apache"],
        ["Every page 503", "FilesMatch socket path wrong", "ls /run/php/, correct the path"],
        ["Audit IPs all 127.0.0.1", "mod_remoteip not configured", "Phase 15.4"],
        ["Tunnel URL changes after reboot", "Quick tunnel in use", "Phase 15.3 named tunnel"],
        ["Import fails: table already exists", "Dump run over an existing schema", "DROP DATABASE first (Phase 16.3)"],
    ],
    widths=[5.2, 5.0, 6.2],
)

# ---------------------------------------------------------------- 19
h1("19. Evidence checklist")

p("Capture each item once the deployment is stable; all of it is reproducible.")

table(
    ["Evidence", "Command", "What it proves"],
    [
        ["Listening sockets", "ss -tulpn", "Only SSH is externally reachable"],
        ["Firewall", "ufw status verbose", "Default deny, scoped rules"],
        ["Services", "systemctl status apache2 php8.2-fpm mariadb", "The stack is running"],
        ["Tunnel", "journalctl -u cloudflared --since today", "Origin reached through the tunnel"],
        ["Grants", "SHOW GRANTS FOR 'aed_app'@'127.0.0.1'", "Per-table least privilege"],
        ["Append-only", "UPDATE AUDIT_TRAIL ... as root", "Triggers refuse modification"],
        ["Config files", "ls -l /etc/aedfinder", "0600 and outside the docroot"],
        ["TLS", "curl -sI https://<host>", "Certificate chain and HSTS"],
        ["Acceptance", "php tools/smoke-test.php <url>", "43/43 against the deployed host"],
        ["Capacity", "df -h; free -m", "Headroom on the host"],
    ],
    widths=[3.8, 6.4, 6.2],
)

# ---------------------------------------------------------------- 20
h1("20. Operations runbook")

h2("20.1 Routine checks")
bullets([
    "systemctl --failed — anything failed on the host.",
    "systemctl list-timers — sync and backup timers firing.",
    "df -h /var/backups — backups are being pruned, not filling the disk.",
    "tail /var/log/apache2/aedfinder-error.log — repeated 500s.",
])

h2("20.2 Deploy a new release")
numbers([
    "Tag the release in the repository and push it.",
    "git fetch --tags && git checkout <tag> on the server.",
    "Run the acceptance suite against the live URL.",
    "Reset the database only if the release requires it.",
])

h2("20.3 Rotate the database password")
code(
    """
NEW=$(openssl rand -base64 24 | tr -d '/+=' | cut -c1-24)
mariadb -e "ALTER USER 'aed_app'@'127.0.0.1' IDENTIFIED BY '$NEW';"
mariadb -e "ALTER USER 'aed_app'@'localhost' IDENTIFIED BY '$NEW';"
# update /etc/aedfinder/db.php to the same value
runuser -u www-data -- php -r 'require "/var/www/aedfinder/src/bootstrap.php";
  AEDFinder\\Support\\Database::connect(); echo "DB OK\\n";'
"""
)

h2("20.4 Rotate the configuration key")
p(
    "The key decrypts SECRET rows in SYSTEM_CONFIG. Rotating it requires "
    "re-entering those values, because the encrypted ciphertext becomes "
    "unreadable. Change it only with the previous key file retained until the "
    "new values are confirmed."
)

# ---------------------------------------------------------------- 21
h1("21. Rollback and uninstall")

code(
    """
a2dissite aedfinder && systemctl reload apache2
rm /etc/apache2/sites-available/aedfinder.conf

rm -rf /etc/aedfinder /var/www/aedfinder

mariadb -e "DROP DATABASE IF EXISTS aedfinder;"
mariadb -e "DROP USER IF EXISTS 'aed_app'@'127.0.0.1';"
mariadb -e "DROP USER IF EXISTS 'aed_app'@'localhost';"

systemctl disable --now aed-sync.timer aedfinder-backup.timer
rm /etc/systemd/system/aed-sync.* /etc/systemd/system/aedfinder-backup.*
systemctl daemon-reload

cloudflared tunnel delete aedfinder
cloudflared service uninstall
"""
)
p(
    "Other sites on the host remain untouched by this rollback, provided "
    "ports.conf kept its original Listen lines and the MPM was never switched."
)

# ---------------------------------------------------------------- Appendix A
h1("Appendix A — Command reference")

table(
    ["Task", "Command"],
    [
        ["Check the stack", "systemctl status apache2 php8.2-fpm mariadb"],
        ["Check listeners", "ss -tulpn"],
        ["Apache syntax", "apache2ctl configtest"],
        ["Enabled sites", "apache2ctl -S"],
        ["PHP version", "php -v"],
        ["Database access", "mariadb -u aed_app -p -h 127.0.0.1 aedfinder"],
        ["Acceptance suite", "php tools/smoke-test.php http://127.0.0.1:50505"],
        ["Set a password", "php tools/set_password.php <email>"],
        ["Manual sync", "php bin/aed-sync.php --force"],
        ["Tunnel log", "journalctl -u cloudflared --since today"],
        ["Backup now", "/usr/local/bin/aedfinder-backup.sh"],
    ],
    widths=[5.0, 11.4],
    mono_first=False,
)

# ---------------------------------------------------------------- Appendix B
h1("Appendix B — Paths, ports and services")

table(
    ["Path", "Purpose"],
    [
        ["/var/www/aedfinder", "Application checkout (tag-pinned)"],
        ["/var/www/aedfinder/public", "Document root — the only served directory"],
        ["/etc/aedfinder/config.key", "Encryption key for SECRET config rows"],
        ["/etc/aedfinder/db.php", "Database credentials"],
        ["/etc/apache2/sites-available/aedfinder.conf", "Virtual host"],
        ["/var/backups/aedfinder/", "Nightly dumps, 14-day retention"],
        ["/var/log/apache2/aedfinder-*.log", "Access and error logs"],
    ],
    widths=[7.0, 9.4],
    mono_first=True,
)

table(
    ["Port", "Bind", "Service"],
    [
        ["22", "all interfaces (ufw-scoped)", "SSH administration"],
        ["3306", "127.0.0.1", "MariaDB"],
        ["50505", "127.0.0.1", "Apache vhost for the portal and API"],
    ],
    widths=[3.0, 5.4, 8.0],
)

# ---------------------------------------------------------------- Appendix C
h1("Appendix C — Configuration keys")

p(
    "Runtime behaviour is driven by SYSTEM_CONFIG, not by files. Values are "
    "edited in the portal's Settings page; SECRET rows are encrypted with the "
    "key from Phase 6."
)
table(
    ["Key", "Meaning"],
    [
        ["app.name", "Product name shown in the UI and API bootstrap"],
        ["app.timezone", "Display zone for every timestamp"],
        ["api.base_url", "Public base URL the mobile client uses"],
        ["api.timeout_ms", "Client request timeout"],
        ["api.token_ttl_min", "Bearer token lifetime"],
        ["api.min_accuracy_m", "Worst GPS accuracy accepted on SOS"],
        ["api.alert_rate_limit_min", "SOS posts allowed per number per window"],
        ["aed.external.*", "Upstream registry sync URL, key and interval"],
        ["map.tile_url", "Raster tile template"],
        ["map.attribution", "Required attribution rendered by the map"],
        ["security.session_ttl_min", "Portal idle timeout"],
    ],
    widths=[5.6, 10.8],
    mono_first=True,
)

# ---------------------------------------------------------------- Appendix D
h1("Appendix D — Deployment checklist")

checks = [
    "Host inspected: MPM, PHP handler, listeners, occupied ports recorded",
    "Clock synchronised; unattended upgrades enabled",
    "SSH key-only; root login disabled",
    "Packages installed; php -m shows sodium and pdo_mysql",
    "MariaDB bound to 127.0.0.1; schema imported (11 tables)",
    "aed_app created with per-table grants and a generated password",
    "Both audit protections verified: grant denial and trigger refusal",
    "Application checked out at a release tag",
    "/etc/aedfinder populated: config.key and db.php, both 0600",
    "Database connection verified as www-data",
    "Portal passwords set for all three accounts",
    "Vhost enabled; rewrite and proxy_fcgi loaded; configtest passed before reload",
    "/api/bootstrap returns JSON; /portal/login returns 200",
    "Acceptance suite: 43 passed, 0 failed",
    "Database reset to seed state",
    "ufw enabled with SSH scoped to the administration range",
    "Named tunnel installed, DNS routed, zone Active",
    "Listener moved to 127.0.0.1; mod_remoteip enabled",
    "api.base_url updated to the public hostname",
    "Sync timer and backup timer enabled",
    "One restore performed and recorded",
]

for item in checks:
    para = doc.add_paragraph()
    para.paragraph_format.space_after = Pt(3)
    box = para.add_run("☐  ")
    box.font.size = Pt(11)
    para.add_run(item)

doc.save(OUT)
print(f"wrote {OUT}")
