from __future__ import annotations

import argparse
import json
import os
import shutil
import subprocess
import urllib.request
from pathlib import Path


# ElevenLabs-Stimme "Konrad Fichte"
VOICE_ID = "loz8rFIyEGZqFnwI07Yo"
MODEL_ID = "eleven_v4"

SPELLING_ALPHABET = {
    "a": "Anton",
    "b": "Berta",
    "c": "Cäsar",
    "d": "Dora",
    "e": "Emil",
    "f": "Friedrich",
    "g": "Gustav",
    "h": "Heinrich",
    "i": "Ida",
    "j": "Julius",
    "k": "Kaufmann",
    "l": "Ludwig",
    "m": "Martha",
    "n": "Nordpol",
    "o": "Otto",
    "p": "Paula",
    "q": "Quelle",
    "r": "Richard",
    "s": "Samuel",
    "t": "Theodor",
    "u": "Ulrich",
    "v": "Viktor",
    "w": "Wilhelm",
    "x": "Xanthippe",
    "y": "Ypsilon",
    "z": "Zacharias",
}

TYPE_TEXT = {
    "dlk": "D L K",
    "elw": "E L W",
    "flb": "F L B",
    "gwas": "G W A S",
    "gwrh": "G W R H",
    "gwsan": "G W San",
    "gwl": "G W L",
    "gww": "G W W",
    "hlf": "H L F",
    "itw": "I T W",
    "kdow": "K D O W",
    "klaf": "K L A F",
    "klb": "K L B",
    "kmb": "K M B",
    "kran": "Kran",
    "mlf": "M L F",
    "nef": "N E F",
    "orgl": "Org L",
    "rtw": "R T W",
    "rw": "R W",
    "tlf": "T L F",
    "tmf": "T M F",
    "vlf": "V L F",
    "wlf": "W L F",
}

# Exakt die regulären Fahrzeuge aus 4_LST/AUBMP.cfg, dazu die Kennungen der
# Hypax-Submod. Versteckte Sammel- und
# Aktions-Einheiten gehören nicht zur Fahrzeugansage des Wachmonitors.
AUENBURG_MONITOR_CALLSIGNS = (
    "1_DLK_1", "1_ELW_1", "1_GWAS_1", "1_HLF_1", "1_HLF_2", "1_KDOW_1", "1_KLAF_1", "1_RTW_A",
    "11_HLF_1", "11_TLF_1",
    "2_ELW_1", "2_HLF_1", "2_ITW_R", "2_KRAN_1", "2_NEF_A", "2_RTW_A", "2_RTW_Z", "2_RW_1",
    "2_TMF_1", "2_WLF_1",
    "3_DLK_1", "3_ELW_1", "3_GWW_1", "3_HLF_1", "3_RTW_A", "3_RTW_B", "3_TLF_1", "3_WLF_1",
    "31_GWL_1", "31_HLF_1",
    "4_ELW_1", "4_GWRH_1", "4_GWSAN_1", "4_HLF_1", "4_ITW_A", "4_KMB_1", "4_NEF_A", "4_NEF_K",
    "4_RTW_A", "4_RTW_B", "4_RTW_R", "4_WLF_1",
    "72_NEF_A", "72_RTW_A", "72_RTW_B", "74_NEF_A", "74_RTW_A", "74_RTW_B",
    # AUBMP Hypax Submod
    "5_NEF_A", "6_NEF_A", "7_NEF_A", "32_NEF_A", "34_NEF_A", "35_NEF_A", "36_NEF_A", "37_NEF_A", "5_ITW_A", "2_MLF_1", "2_WLF_K_1", "6_RTW_A", "6_RTW_B", "7_RTW_A", "7_RTW_B",
    "1_RTW_1", "2_RTW_1", "2_RTW_5", "2_NEF_1", "2_ITW_9", "3_RTW_1", "3_RTW_2", "4_NEF_1", "4_RTW_1", "4_RTW_2", "4_RTW_9", "5_ITW_1", "5_NEF_1", "6_NEF_1", "6_RTW_1", "6_RTW_2", "7_NEF_1", "7_RTW_1", "7_RTW_2",
    "2_DLK_1", "3_TMF_1", "4_DLK_1", "4_ORGL_1",
    "41_NEF_1", "41_RTW_1", "41_RTW_2", "41_RTW_9", "21_NEF_1", "42_NEF_1", "42_ITW_1",
    "Christoph_82", "Christoph_84", "0_KLB_1", "0_FLB_1",
    "2_TLF_1", "4_VLF_1",
)


# Zahlen als Wörter, sonst liest die Stimme "1." als "erste".
ONES = ["null", "eins", "zwei", "drei", "vier", "fünf", "sechs", "sieben", "acht", "neun", "zehn", "elf", "zwölf"]
TENS = {2: "zwanzig", 3: "dreißig", 4: "vierzig", 5: "fünfzig", 6: "sechzig", 7: "siebzig", 8: "achtzig", 9: "neunzig"}


def number_text(number: int) -> str:
    if number < 13:
        return ONES[number]
    tens, ones = divmod(number, 10)
    if ones == 0:
        return TENS[tens]
    return ("ein" if ones == 1 else ONES[ones]) + "und" + TENS[tens]


def callsign_text(identifier: str) -> str:
    if identifier.startswith("Christoph_"):
        return "Christoph " + number_text(int(identifier.split("_")[1]))
    if identifier == "0_KLB_1":
        return "K L B Bad Greifszoll"
    if identifier == "0_FLB_1":
        return "F L B Oberschwaben"
    if identifier == "2_WLF_K_1":
        return "zwei, W L F K, eins"
    station, vehicle_type, suffix = identifier.split("_", maxsplit=2)
    spoken_suffix = SPELLING_ALPHABET[suffix.lower()] if suffix.isalpha() else number_text(int(suffix))
    return ", ".join((number_text(int(station)), TYPE_TEXT[vehicle_type.lower()], spoken_suffix))


def fragments() -> dict[str, str]:
    result = {"intro.mp3": "Einsatz für:"}
    result.update({
        f"callsigns/{identifier.lower()}.mp3": callsign_text(identifier)
        for identifier in AUENBURG_MONITOR_CALLSIGNS
    })
    return result


def speak(text: str, api_key: str) -> bytes:
    request = urllib.request.Request(
        f"https://api.elevenlabs.io/v1/text-to-speech/{VOICE_ID}?output_format=mp3_44100_128",
        data=json.dumps({"text": text, "model_id": MODEL_ID}).encode("utf-8"),
        headers={"xi-api-key": api_key, "Content-Type": "application/json", "Accept": "audio/mpeg"},
    )
    with urllib.request.urlopen(request, timeout=60) as response:
        return response.read()


def generate_one(output: Path, relative_path: str, text: str, api_key: str, force: bool) -> None:
    target = output / relative_path
    if not force and target.is_file() and target.stat().st_size > 0:
        return
    target.parent.mkdir(parents=True, exist_ok=True)
    raw = target.with_suffix(".raw.mp3")
    raw.write_bytes(speak(text, api_key))
    ffmpeg = shutil.which("ffmpeg")
    if not ffmpeg:
        raw.replace(target)
        return
    # Stille vorn und hinten weg, dann 0,5 Sekunden Pause bis zum nächsten Fahrzeug
    subprocess.run(
        [
            ffmpeg, "-y", "-v", "error", "-i", str(raw),
            "-af",
            "silenceremove=start_periods=1:start_duration=0.03:start_threshold=-45dB,"
            "areverse,silenceremove=start_periods=1:start_duration=0.03:start_threshold=-45dB,"
            "areverse,apad=pad_dur=0.5",
            "-c:a", "libmp3lame", "-q:a", "3", str(target),
        ],
        check=True,
    )
    raw.unlink()


def generate(output: Path, api_key: str, force: bool = False) -> None:
    items = fragments()
    for relative_path, text in items.items():
        generate_one(output, relative_path, text, api_key, force)
    expected_files = {output / relative_path for relative_path in items}
    for generated_file in output.rglob("*.mp3"):
        if generated_file not in expected_files:
            generated_file.unlink()
    (output / "manifest.json").write_text(
        json.dumps(
            {
                "voice": "ElevenLabs Konrad Fichte",
                "voice_id": VOICE_ID,
                "model": MODEL_ID,
                "spelling_alphabet": SPELLING_ALPHABET,
                "source": "AUBMP/4_LST/AUBMP.cfg",
                "callsigns": list(AUENBURG_MONITOR_CALLSIGNS),
                "pause_seconds": 0.5,
                "files": len(items),
            },
            ensure_ascii=False,
            indent=2,
        )
        + "\n",
        encoding="utf-8",
    )


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument(
        "--output",
        type=Path,
        default=Path("frontend/public/sounds/monitor/tts-konrad"),
    )
    parser.add_argument("--force", action="store_true")
    parser.add_argument("--manifest-only", action="store_true")
    args = parser.parse_args()
    api_key = os.environ.get("ELEVENLABS_API_KEY", "")
    if not api_key and not args.manifest_only:
        raise SystemExit("ELEVENLABS_API_KEY fehlt")
    if args.manifest_only:
        # Dateien sind schon da, nur Manifest schreiben (fehlende Dateien würden sonst angefragt)
        missing = [path for path in fragments() if not (args.output / path).is_file()]
        if missing:
            raise SystemExit(f"fehlende Dateien: {missing}")
    generate(args.output, api_key, False)


if __name__ == "__main__":
    main()
