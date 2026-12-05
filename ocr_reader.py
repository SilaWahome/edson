import sys
import os
import json
import re
from pathlib import Path
from PIL import Image

try:
    from rapidocr_onnxruntime import RapidOCR
    ocr_engine = RapidOCR()
except Exception as e:
    ocr_engine = None
    engine_init_error = str(e)

PRODUCT_KEYWORDS = {
    "NL-GI01": ["nl-gi01", "gi vital", "vital softgel", "gi01"],
    "NL-PAD02": ["nl-pad02", "anion", "sanitary napkin", "pad02", "magnetic pad"],
    "NL-CAL03": ["nl-cal03", "calcium", "calcium iron zinc", "chewable tablets", "cal03"],
    "NL-COR04": ["nl-cor04", "cordyceps", "vitality coffee", "cor04", "coro4"],
    "NL-KUD05": ["nl-kud05", "kuding", "kuding tea", "kud05"],
    "NL-WIN06": ["nl-win06", "moutai", "health wine", "herbal wine", "win06"],
    "NL-HYP07": ["nl-hyp07", "hypoglycemic", "balance capsules", "hyp07"],
    "NL-DTX08": ["nl-dtx08", "detox pro", "cellular cleanse", "cleanse pack", "dtx08"]
}

QTY_REGEXES = [
    re.compile(r'(?:qty|quantity|count|pieces?|pcs|units?|packs?|boxes?|ctn|cartons?)\s*[:=\-.]?\s*(\d+)', re.IGNORECASE),
    re.compile(r'(\d+)\s*(?:pcs|pieces?|units?|packs?|boxes?|ctn|cartons?)', re.IGNORECASE),
    re.compile(r'[xX*]\s*(\d+)\b'),
    re.compile(r'\b(\d+)\s*[xX*]\b'),
    re.compile(r'^\s*(\d+)\s*$')
]

def parse_digits_and_quantities(ocr_results):
    lines = []
    quantities = []
    all_numbers = []
    
    if not ocr_results:
        return {"lines": [], "quantities": [], "all_numbers": []}

    for item in ocr_results:
        text = str(item[1]).strip()
        confidence = float(item[2]) if len(item) > 2 else 0.85
        lines.append({"text": text, "confidence": round(confidence, 3)})

        # Check for explicit quantity patterns
        for pat in QTY_REGEXES:
            m = pat.search(text)
            if m:
                try:
                    val = int(m.group(1))
                    if 0 < val < 1000000:
                        quantities.append({
                            "text": text,
                            "value": val,
                            "confidence": round(confidence, 3)
                        })
                        break
                except:
                    pass

        # Extract all integer tokens
        tokens = re.findall(r'\b\d+\b', text)
        for t in tokens:
            try:
                num = int(t)
                all_numbers.append(num)
            except:
                pass

    return {
        "lines": lines,
        "quantities": quantities,
        "all_numbers": all_numbers
    }

def find_quantity_for_matched_line(idx, lines, prod_code):
    line_obj = lines[idx]
    line = line_obj["text"].strip()

    # 1. Check current line with explicit quantity regexes
    for pat in QTY_REGEXES:
        m = pat.search(line)
        if m:
            try:
                val = int(m.group(1))
                if 0 < val < 100000:
                    return val, line, line_obj.get("confidence", 0.90)
            except:
                pass

    # 2. Check next line (for multi-column table where Qty is on adjacent box)
    if idx + 1 < len(lines):
        next_obj = lines[idx + 1]
        next_line = next_obj["text"].strip()
        for pat in QTY_REGEXES:
            m = pat.search(next_line)
            if m:
                try:
                    val = int(m.group(1))
                    if 0 < val < 100000:
                        combined_text = f"{line} | {next_line}"
                        return val, combined_text, min(line_obj.get("confidence", 0.90), next_obj.get("confidence", 0.90))
                except:
                    pass

        # If next line is just a plain number
        next_nums = [int(n) for n in re.findall(r'\b\d+\b', next_line) if 0 < int(n) < 100000]
        if next_nums:
            return next_nums[0], f"{line} | {next_line}", line_obj.get("confidence", 0.88)

    # 3. Fallback: Check numeric tokens on current line (excluding list index or product code digits)
    clean_line = re.sub(r'^\s*\d+[\.\)]\s*', '', line)
    code_digits = re.findall(r'\d+', prod_code)
    for cd in code_digits:
        clean_line = clean_line.replace(cd, '')
    nums = [int(n) for n in re.findall(r'\b\d+\b', clean_line) if 0 < int(n) < 100000]
    if nums:
        return nums[-1], line, line_obj.get("confidence", 0.85)

    return None, line, line_obj.get("confidence", 0.85)

def match_catalog_items(lines, catalog):
    matched_items = []

    for prod in catalog:
        pid = prod["id"]
        code = prod.get("code", "")
        name = prod.get("name", "")
        keywords = PRODUCT_KEYWORDS.get(code, [code.lower(), name.lower()[:15]])

        for i, line_obj in enumerate(lines):
            line_text = line_obj["text"].strip()
            line_lower = line_text.lower()

            has_match = any(kw in line_lower for kw in keywords)
            if has_match:
                best_qty, matched_text, conf = find_quantity_for_matched_line(i, lines, code)
                if best_qty is not None:
                    matched_items.append({
                        "product_id": pid,
                        "code": prod["code"],
                        "name": prod["name"],
                        "detected_qty": best_qty,
                        "confidence": conf,
                        "matched_line": matched_text,
                        "current_stock": int(prod.get("stock_quantity", 0))
                    })
                    break

    return matched_items

def analyze_document(image_path: str, doc_type: str = "STOCK_OUT", declared_qty: int = 0, product_code: str = "", catalog_path: str = ""):
    if not os.path.exists(image_path):
        return {
            "success": False,
            "error": f"Image file not found: {image_path}"
        }

    if ocr_engine is None:
        return {
            "success": False,
            "error": f"OCR Engine initialization failed: {engine_init_error}"
        }

    try:
        ocr_result, elapse = ocr_engine(image_path)
    except Exception as ex:
        return {
            "success": False,
            "error": f"OCR processing error: {str(ex)}"
        }

    parsed = parse_digits_and_quantities(ocr_result)
    declared_qty = int(declared_qty) if declared_qty else 0

    # Load catalog if available
    catalog = []
    if catalog_path and os.path.exists(catalog_path):
        try:
            with open(catalog_path, 'r', encoding='utf-8') as cf:
                catalog = json.load(cf)
        except:
            catalog = []

    # Check if multi-product mode is requested
    is_multi = (product_code.upper() in ["ALL", "MULTI", ""] or not product_code) and len(catalog) > 0

    if is_multi:
        matched_products = match_catalog_items(parsed["lines"], catalog)
        total_units_detected = sum(p["detected_qty"] for p in matched_products)
        
        status = "SCANNED"
        status_title = f"Multi-Product Waybill: {len(matched_products)} Line Items Detected"
        notes = []

        if matched_products:
            notes.append(f"Auto-matched {len(matched_products)} products across catalog with {total_units_detected} total units.")
            if declared_qty > 0:
                if total_units_detected == declared_qty:
                    status = "VERIFIED_MATCH"
                    status_title = f"Verified Batch Match: {total_units_detected} Total Units Reconciled"
                    notes.append(f"✅ Declared batch total ({declared_qty}) matches sum of line item quantities exactly.")
                else:
                    status = "DISCREPANCY"
                    status_title = f"Discrepancy: Detected {total_units_detected} vs Declared {declared_qty}"
                    notes.append(f"⚠️ Declared batch quantity ({declared_qty}) differs from detected line sum ({total_units_detected}).")
            else:
                status = "VERIFIED_MATCH"
        else:
            notes.append("No specific catalog products were matched on this document slip. View raw extracted lines below.")

        return {
            "success": True,
            "is_multi_product": True,
            "image_path": image_path,
            "document_type": doc_type,
            "product_code": "ALL",
            "declared_quantity": declared_qty,
            "total_detected_units": total_units_detected,
            "detected_products": matched_products,
            "matched": len(matched_products) > 0,
            "verification_status": status,
            "status_title": status_title,
            "notes": " • ".join(notes),
            "total_lines_detected": len(parsed["lines"]),
            "detected_lines": parsed["lines"],
            "all_digits": list(set(parsed["all_numbers"]))
        }

    # Single-product targeted mode
    matched = False
    match_type = "NONE"
    best_matching_digit = None
    verification_notes = []

    extracted_qty_vals = [q["value"] for q in parsed["quantities"]]
    if declared_qty > 0:
        if declared_qty in extracted_qty_vals:
            matched = True
            match_type = "EXACT_QUANTITY_KEYWORD"
            best_matching_digit = declared_qty
            verification_notes.append(f"✅ Digit Verified: Document explicitly specifies quantity '{declared_qty}'.")
        elif declared_qty in parsed["all_numbers"]:
            matched = True
            match_type = "NUMERIC_TOKEN_MATCH"
            best_matching_digit = declared_qty
            verification_notes.append(f"✅ Digit Verified: Document contains numeric value '{declared_qty}' corresponding to declared units.")
        else:
            verification_notes.append(f"⚠️ Discrepancy: Declared quantity ({declared_qty}) was NOT found in document numbers. Extracted digits: {list(set(parsed['all_numbers']))[:8]}")
    else:
        if extracted_qty_vals:
            best_matching_digit = extracted_qty_vals[0]
            verification_notes.append(f"ℹ️ Document contains detected quantity: {best_matching_digit}")
        else:
            verification_notes.append("ℹ️ Document scanned. Please specify a declared quantity to reconcile.")

    if declared_qty > 0 and matched:
        status = "VERIFIED_MATCH"
    elif declared_qty > 0 and not matched:
        status = "DISCREPANCY"
    else:
        status = "SCANNED"

    return {
        "success": True,
        "is_multi_product": False,
        "image_path": image_path,
        "document_type": doc_type,
        "product_code": product_code,
        "declared_quantity": declared_qty,
        "detected_best_quantity": best_matching_digit,
        "matched": matched,
        "match_type": match_type,
        "verification_status": status,
        "status_title": "Verified Match (Digits Confirmed)" if status == "VERIFIED_MATCH" else ("Discrepancy Detected" if status == "DISCREPANCY" else "Document Scanned"),
        "notes": " • ".join(verification_notes),
        "total_lines_detected": len(parsed["lines"]),
        "detected_lines": parsed["lines"],
        "extracted_quantities": parsed["quantities"],
        "all_digits": list(set(parsed["all_numbers"]))
    }

if __name__ == "__main__":
    if len(sys.argv) < 2:
        print(json.dumps({
            "success": False,
            "error": "Usage: python ocr_reader.py <image_path> [doc_type] [declared_qty] [product_code] [catalog_json_path]"
        }))
        sys.exit(1)

    img_file = sys.argv[1]
    d_type = sys.argv[2] if len(sys.argv) > 2 else "STOCK_OUT"
    d_qty = int(sys.argv[3]) if len(sys.argv) > 3 and sys.argv[3].isdigit() else 0
    p_code = sys.argv[4] if len(sys.argv) > 4 else ""
    c_path = sys.argv[5] if len(sys.argv) > 5 else ""

    result = analyze_document(img_file, d_type, d_qty, p_code, c_path)
    print(json.dumps(result, indent=2))
