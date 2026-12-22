"""Read gh api --paginate --slurp output and ensure the new release is indexed."""

import hashlib
import io
import json
import re
import sys
from itertools import chain
from pathlib import Path
from urllib.request import urlopen
from zipfile import ZipFile

plugin = json.loads(Path("composer.json").read_text())
expected_version = sys.argv[1]
versions = {}

for release in chain.from_iterable(json.load(sys.stdin)):
    tag = release["tag_name"]
    if release["draft"] or release["prerelease"] or not re.fullmatch(r"v?\d+\.\d+\.\d+", tag):
        continue

    version = tag.removeprefix("v")
    filename = f"fame-lahjoitukset-{version}.zip"
    assets = {asset["name"]: asset for asset in release["assets"] if asset["state"] == "uploaded"}
    if filename not in assets:
        # Another release can still be building when this workflow runs.
        print(f"Skipping {tag}: {filename} has not been uploaded", file=sys.stderr)
        continue
    if version in versions:
        sys.exit(f"Duplicate release for {filename}")

    url = assets[filename]["browser_download_url"]
    with urlopen(url, timeout=30) as response:
        data = response.read()
    with ZipFile(io.BytesIO(data)) as archive:
        # Older releases put the plugin files at the root of the ZIP.
        root = "" if "fame-lahjoitukset.php" in archive.namelist() else "fame-lahjoitukset/"
        archive.getinfo(root + "vendor/autoload.php")
        archive.getinfo(root + "build/Blocks/donation-form/view.js")
        header = archive.read(root + "fame-lahjoitukset.php").decode()
        php = re.search(r"Requires PHP:\s*([\d.]+)", header)
        if not php or not re.search(rf"Version:\s*{re.escape(version)}\s", header):
            sys.exit(f"Invalid plugin header in {filename}")

    versions[version] = {
        "name": plugin["name"],
        "type": plugin["type"],
        "license": plugin["license"],
        "version": version,
        "time": release["published_at"],
        "require": {"php": f">={php.group(1)}", "composer/installers": "^2.0"},
        "extra": {"installer-name": "fame-lahjoitukset"},
        "dist": {"type": "zip", "url": url, "shasum": hashlib.sha1(data).hexdigest()},
    }

if not versions:
    sys.exit("No stable Lahjoitin releases found")
if expected_version and expected_version not in versions:
    sys.exit(f"Missing release {expected_version} in packages.json")

print(json.dumps({"packages": {plugin["name"]: versions}}, indent=2))
