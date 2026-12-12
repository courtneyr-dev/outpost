"""Reconcile PHPUnit 9 discovery with the cases that actually finished."""
import collections
import subprocess
import sys
import xml.etree.ElementTree as ET

suite = sys.argv[1]
minimum = {"unit": 2110, "integration": 726}[suite]
listing = subprocess.check_output(
    ["vendor/bin/phpunit", "--testsuite=" + suite, "--list-tests"], text=True
)
expected = collections.Counter(
    line[3:] for line in listing.splitlines() if line.startswith(" - ")
)
# PHPUnit 9 lists the live group even though phpunit.xml.dist excludes it.
if suite == "unit":
    for method in ("test_live_oembed_returns_expected_contract", "test_live_mapping_produces_expected_h_entry_keys"):
        key = r"Outpost\Tests\Unit\SourceSpotifyLiveTest::" + method
        if expected.pop(key, 0) != 1:
            sys.exit("Unexpected live test inventory")
        print(f"Separate live suite, excluded from CI: {key}")

report = ET.parse(f"junit-{suite}.xml").getroot().find("testsuite")
actual = collections.Counter()
for case in report.iter("testcase"):
    name = case.attrib["name"].replace(" with data set ", "", 1)
    key = case.attrib["class"] + "::" + name
    if any(case.find(tag) is not None for tag in ("skipped", "error", "failure")):
        sys.exit(f"Unfinished or failed case: {key}")
    actual[key] += 1
    if suite == "integration":
        print(f"{key} ({case.attrib['assertions']} assertions)")

print(f"{suite}: {sum(expected.values())} discovered, {sum(actual.values())} completed")
if any(int(report.attrib[k]) for k in ("skipped", "errors", "failures", "warnings")):
    sys.exit("JUnit reports skips, errors, failures or warnings")
if len(expected) < minimum or expected != actual or int(report.attrib["tests"]) != sum(actual.values()):
    sys.exit(f"Expected at least {minimum} unique cases. Missing: {list(expected-actual)[:10]}, unexpected: {list(actual-expected)[:10]}")
