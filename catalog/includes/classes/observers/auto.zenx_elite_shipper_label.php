<?php
/**
 * zenX Elite Shipper customer label cleanup.
 *
 * Templates print shipping options as "{module} ({method title})"
 * and skip quotes whose module label is empty, so the module
 * quotes under the generic label "Shipping" and this observer
 * strips the "Shipping (...)" wrapper on the rendered estimator /
 * checkout rows: shoppers see just the method or carrier service
 * title (e.g. "USPS Ground Advantage", "Pickup at Our Store"),
 * never the plugin name and no parentheses. It also injects
 * the customer freight delivery picker (Residential /
 * Commercial / Terminal Pickup) into the estimator and
 * checkout only when a freight rate is actually quoted
 * (never on parcel-only, pickup, local-delivery or
 * free-shipping quotes). All-freight quotes put it under
 * the Available Shipping Methods title; mixed carts put it
 * directly above the first freight option, so freight
 * options sit under the picker and pickup/parcel options
 * above it are not governed by it. The choice is kept in
 * a cookie the
 * shipping module reads when rating freight. A bare "Shipping"
 * legend is hidden. Re-runs after AJAX shipping-section
 * refreshes. Display only — the stored order shipping title is
 * built from the same generic label, so orders/invoices read
 * "Shipping (method title)" with no plugin name either.
 *
 * @license GNU General Public License v2.0
 */
class zcObserverZenxEliteShipperLabel extends base
{
    /** @var bool Injection already echoed for this request. */
    private static bool $injected = false;

    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_FOOTER_END',
            'NOTIFY_SHIPPING_MODULE_GET_ALL_QUOTES',
            'NOTIFY_HEADER_START_SHOPPING_CART',
            'NOTIFY_HEADER_START_CHECKOUT_SHIPPING',
            'NOTIFY_HEADER_START_ZENX_CHECKOUT',
        ]);
    }

    public function update(&$class, $eventID, $paramsArray = [])
    {
        global $current_page_base;
        $page = (string)$current_page_base;

        if (str_starts_with($eventID, 'NOTIFY_HEADER_START_')
            && isset($_GET['zenx_elite_terminal_info'])) {
            // Fresh terminal data for the picker box after an
            // AJAX shipping requote: the footer script's copy is
            // from page load and goes stale when the carrier or
            // ZIP changes without a full page reload.
            $terminal = (isset($_SESSION['zenx_elite_terminal'])
                && is_array($_SESSION['zenx_elite_terminal']))
                ? $_SESSION['zenx_elite_terminal'] : [];
            header('Content-Type: application/json');
            echo json_encode([
                'has_freight' => !empty(
                    $_SESSION['zenx_elite_has_freight_quote']),
                'carrier' => (string)($terminal['carrier'] ?? ''),
                'address' => (string)($terminal['address'] ?? ''),
                'phone' => (string)($terminal['phone'] ?? ''),
            ]);
            exit;
        }

        if ($eventID === 'NOTIFY_SHIPPING_MODULE_GET_ALL_QUOTES') {
            // Popup estimator only: it has no footer, so the
            // footer hook below never fires there.
            if ($page !== 'popup_shipping_estimator' || self::$injected) {
                return;
            }
            self::$injected = true;
            echo self::labelCleanupScript(true);
            return;
        }

        $pages = [
            'checkout_shipping',
            'checkout_one',
            'zenx_checkout',
            'shopping_cart',
        ];
        if (!in_array($page, $pages, true) || self::$injected) {
            return;
        }
        self::$injected = true;
        echo self::labelCleanupScript();
    }

    /**
     * Strip the "Shipping (...)" wrapper templates put around
     * every method title. Also strips a legacy
     * "zenX Elite Shipper (...)" wrapper if a template override
     * still prints the plugin name.
     */
    public static function labelCleanupScript(bool $defer = false): string
    {
        $picker = !defined(
            'MODULE_SHIPPING_ZENXELITESHIPPER_CUSTOMER_DELIVERY_PICKER')
            || strtolower((string)constant(
                'MODULE_SHIPPING_ZENXELITESHIPPER_CUSTOMER_DELIVERY_PICKER'))
                !== 'false';
        $terminal = (isset($_SESSION['zenx_elite_terminal'])
            && is_array($_SESSION['zenx_elite_terminal']))
            ? $_SESSION['zenx_elite_terminal'] : [];
        $terminalJson = json_encode([
            'carrier' => (string)($terminal['carrier'] ?? ''),
            'address' => (string)($terminal['address'] ?? ''),
            'phone' => (string)($terminal['phone'] ?? ''),
        ]);
        $hasFreight = !empty($_SESSION['zenx_elite_has_freight_quote']);
        return '<script>(function(){'
            . 'var PICKER=' . ($picker ? 'true' : 'false') . ';'
            . 'var HAS_FREIGHT=' . ($hasFreight ? 'true' : 'false') . ';'
            . 'var TERMINAL=' . $terminalJson . ';'
            . 'function clean(){'
            . 'document.querySelectorAll('
            . '"#seQuoteResults td:first-child,fieldset label,fieldset legend")'
            . '.forEach(function(el){'
            . 'var t=(el.textContent||"").trim();'
            . 'if(el.tagName==="LEGEND"){'
            . 'if(t==="Shipping"||t==="zenX Elite Shipper")'
            . '{el.style.display="none";}'
            . 'return;}'
            . 'if(el.querySelectorAll("input,select,button").length>0)return;'
            // Preserve HTML method titles (pickup address on its
            // own <br> line): stripping via textContent glued
            // "...Springfield" and "123 Main Street..." together.
            // innerHTML serialises the template's &nbsp; between
            // "Shipping" and "(" as the literal entity, which \s
            // does not match, so allow it explicitly or the
            // anchored match misses on the estimator.
            . 'var h=(el.innerHTML||"").trim();'
            . 'var m=h.match(/^(?:Shipping|zenX Elite Shipper)(?:\s|&nbsp;)+\((.*)\)$/s);'
            . 'if(m){el.innerHTML=m[1].trim();return;}'
            . 'var c=el.cloneNode(true);'
            . 'c.querySelectorAll("br").forEach(function(br){'
            . 'br.replaceWith(document.createTextNode(" - "));});'
            . 'var ct=(c.textContent||"").replace(/\s+/g," ").trim();'
            . 'var cm=ct.match(/^(?:Shipping|zenX Elite Shipper)\s+\((.*)\)$/s);'
            // The wrapper can sit inside a <label> or other
            // markup, so the anchored HTML match above misses
            // it. Unwrap in the HTML instead of flattening to
            // text: flattening turned every <br> in a
            // multi-shipment title into " - " and ran the
            // shipments together as one paragraph.
            . 'if(cm){var h2=h.replace(/(?:Shipping|zenX Elite Shipper)(?:\s|&nbsp;)*\(/,"");'
            . 'var lp=h2.lastIndexOf(")");'
            . 'if(lp>=0)h2=h2.slice(0,lp)+h2.slice(lp+1);'
            . 'el.innerHTML=h2;}'
            . '});picker();}'
            . 'function renderTerminal(div,cur){'
            . 'var old=div.querySelector(".zenx-elite-terminal");'
            . 'if(old)old.remove();'
            . 'if(cur!=="Terminal Pickup"||!TERMINAL.address)return;'
            . 'var tb=document.createElement("div");'
            . 'tb.className="zenx-elite-terminal";'
            . 'tb.style.cssText="background:#f4f8fb;border:1px dashed #1f6fb2;'
            . 'border-radius:.75rem;padding:10px 12px;margin-top:10px;box-sizing:border-box";'
            . 'var th=document.createElement("div");'
            . 'th.style.cssText="font-size:12px;font-weight:700;color:#17365d;line-height:1.4";'
            . 'th.textContent=TERMINAL.carrier||"";tb.appendChild(th);'
            . 'var ta=document.createElement("div");'
            . 'ta.style.cssText="font-size:12px;color:#555;line-height:1.4";'
            . 'ta.textContent=TERMINAL.address;tb.appendChild(ta);'
            . 'if(TERMINAL.phone){var tp=document.createElement("div");'
            . 'tp.style.cssText="font-size:12px;color:#555;line-height:1.4";'
            . 'tp.textContent="Phone: "+TERMINAL.phone;tb.appendChild(tp);}'
            . 'var dir=document.createElement("a");'
            . 'dir.href="https://www.google.com/maps/dir/?api=1&destination="'
            . '+encodeURIComponent(((TERMINAL.carrier||"")+" "+TERMINAL.address).trim());'
            . 'dir.target="_blank";dir.rel="noopener noreferrer";'
            . 'dir.textContent="Get Directions";'
            . 'dir.style.cssText="display:inline-block;margin-top:8px;background:#1f6fb2;'
            . 'color:#fff;padding:7px 16px;border-radius:999px;font-size:12px;'
            . 'font-weight:700;text-decoration:none;line-height:1.4";'
            . 'tb.appendChild(dir);'
            . 'var tw=document.createElement("div");'
            . 'tw.style.cssText="font-size:12px;color:#c0392b;line-height:1.4;margin-top:8px";'
            . 'tw.textContent="* Bring photo ID and your order confirmation for terminal pickup.";'
            . 'tb.appendChild(tw);div.appendChild(tb);}'
            . 'function removePicker(){'
            . 'var div=document.getElementById("zenxEliteDeliveryPicker");'
            . 'if(!div)return;var tr=div.closest("tr");'
            . 'if(tr&&tr.querySelectorAll("td").length===1)tr.remove();'
            . 'else div.remove();}'
            . 'function quoteRowsText(){var rows=[];'
            . 'document.querySelectorAll("#seQuoteResults td:first-child,'
            . '#shippingEstimatorContent td:first-child,fieldset label,'
            . '[id*=shipping] label,.shipping-method,[class*=shipping-method]")'
            . '.forEach(function(el){'
            . 'if(el.closest("#zenxEliteDeliveryPicker"))return;'
            . 'var t=(el.textContent||"").replace(/\s+/g," ").trim();'
            . 't=t.split(/\bDebug:/i)[0].trim();'
            . 'if(t)rows.push(t);});return rows.join(" | ");}'
            . 'function domHasFreight(rows){'
            . 'return /(?:^|\(|\|)\s*Freight\s*(?:—|–|-)/i.test(rows)'
            . '||/\(Freight\)/i.test(rows)'
            . '||/\b\d+\s+Pallets?\b/i.test(rows);}'
            . 'var pickerStateSig=null,pickerStateFetching=false,'
            . 'pickerStateConfirmed=false,pickerStateFirst=true;'
            . 'function refreshPickerState(rows){'
            . 'var cur=(document.cookie.match('
            . '/(?:^|; )zenx_elite_delivery_location=([^;]*)/)||[])[1];'
            . 'cur=cur?decodeURIComponent(cur):"Residence";'
            . 'var pc=document.querySelector("input[name=postcode]");'
            . 'var sig=rows+"#"+(pc?pc.value:"")+"#"+cur;'
            . 'if(sig===pickerStateSig)return sig;'
            . 'pickerStateSig=sig;pickerStateConfirmed=false;'
            . 'var page=(new URLSearchParams(window.location.search))'
            . '.get("main_page")||"shopping_cart";'
            . 'if(["shopping_cart","checkout_shipping","zenx_checkout"]'
            . '.indexOf(page)===-1){'
            . 'if(pickerStateFirst){pickerStateConfirmed=true;}'
            . 'else{HAS_FREIGHT=false;}'
            . 'pickerStateFirst=false;return sig;}'
            . 'pickerStateFirst=false;'
            . 'if(pickerStateFetching)return sig;'
            . 'pickerStateFetching=true;'
            . 'fetch("index.php?main_page="+encodeURIComponent(page)'
            . '+"&zenx_elite_terminal_info=1",'
            . '{credentials:"same-origin",headers:{"Accept":"application/json"}})'
            . '.then(function(r){return r.json();})'
            . '.then(function(d){pickerStateFetching=false;'
            . 'if(sig!==pickerStateSig){pickerStateSig=null;'
            . 'refreshPickerState(quoteRowsText());return;}'
            . 'HAS_FREIGHT=!!(d&&d.has_freight);'
            . 'pickerStateConfirmed=true;'
            . 'if(d&&(d.address||"")!==""){TERMINAL=d;}'
            . 'picker();})'
            . '.catch(function(){pickerStateFetching=false;});'
            . 'return sig;}'
            . 'function quoteRowEls(){var els=[];'
            . 'document.querySelectorAll("#seQuoteResults tr,'
            . '#shippingEstimatorContent tr,.shipping-method,'
            . '[class*=shipping-method],fieldset label")'
            . '.forEach(function(el){'
            . 'if(el.closest("#zenxEliteDeliveryPicker"))return;'
            . 'var t=(el.textContent||"").replace(/\s+/g," ").trim();'
            . 'if(t.length<4)return;'
            . 'if(/^Available Shipping Methods\b/.test(t))return;'
            . 'if(/SELECT YOUR DELIVERY LOCATION TYPE/.test(t))return;'
            . 'els.push({el:el,text:t});});return els;}'
            . 'function picker(){if(!PICKER){removePicker();return;}'
            . 'var rows=quoteRowsText();'
            . 'var sig=refreshPickerState(rows);'
            . 'var show=domHasFreight(rows)'
            . '||(HAS_FREIGHT&&pickerStateConfirmed&&sig===pickerStateSig);'
            . 'if(!show){removePicker();return;}'
            // Mixed cart (some options freight, some pickup/
            // parcel): the picker belongs directly above the
            // first freight option, so freight options sit
            // under it and pickup/parcel options above it are
            // not governed by a delivery-location choice they
            // do not use. All-freight quotes keep the picker
            // under the Available Shipping Methods title.
            . 'var rowEls=quoteRowEls(),freightRow=null,nonFreight=false;'
            . 'rowEls.forEach(function(r){'
            . 'if(domHasFreight(r.text)){if(!freightRow)freightRow=r;}'
            . 'else{nonFreight=true;}});'
            . 'var mixed=!!(freightRow&&nonFreight);'
            . 'var placement=mixed'
            . '?"freight:"+freightRow.text.slice(0,120):"title";'
            . 'var existing=document.getElementById("zenxEliteDeliveryPicker");'
            . 'if(existing&&existing.dataset.placement===placement){'
            . 'var cur0=(document.cookie.match('
            . '/(?:^|; )zenx_elite_delivery_location=([^;]*)/)||[])[1];'
            . 'cur0=cur0?decodeURIComponent(cur0):"Residence";'
            . 'renderTerminal(existing,cur0);return;}'
            . 'if(existing)removePicker();'
            . 'var anchor=null,after=true;'
            . 'if(mixed){anchor=freightRow.el;after=false;}'
            . 'else{document.querySelectorAll("th,td,h2,h3,h4,legend,div,span,p")'
            . '.forEach(function(el){if(anchor)return;'
            . 'var tx=(el.textContent||"").trim();'
            . 'if(tx==="Available Shipping Methods"'
            . '||tx.indexOf("Available Shipping Methods")===0'
            . '&&tx.length<60){anchor=el.closest("tr")||el;}});}'
            . 'if(!anchor){anchor=document.querySelector("#seQuoteResults")'
            . '||document.querySelector("#shippingEstimatorContent")'
            . '||document.querySelector("[id*=shipping] fieldset")'
            . '||document.querySelector("fieldset legend");after=false;}'
            . 'if(!anchor)return;'
            . 'var cur=(document.cookie.match('
            . '/(?:^|; )zenx_elite_delivery_location=([^;]*)/)||[])[1];'
            . 'cur=cur?decodeURIComponent(cur):"Residence";'
            . 'var opts=[["Residence","Residential / Home — Curbside with Liftgate"],'
            . '["Commercial - No Dock","Commercial Business — No Forklift or Dock"],'
            . '["Commercial - With Dock","Commercial with Dock — Has Forklift or Dock"],'
            . '["Construction Site","Construction Site — Job-site or Limited Access"],'
            . '["Terminal Pickup","Terminal Pickup — Pick up at Carrier Dock"]];'
            . 'var div=document.createElement("div");'
            . 'div.id="zenxEliteDeliveryPicker";'
            . 'div.style.cssText="margin:10px 0;padding:12px 14px;border:1px solid #d7e3ee;border-left:4px solid #1f6fb2;border-radius:8px;background:#fbfdff;box-sizing:border-box";'
            . 'var lab=document.createElement("label");'
            . 'lab.htmlFor="zenxEliteDeliverySelect";'
            . 'lab.textContent="SELECT YOUR DELIVERY LOCATION TYPE";'
            . 'lab.style.cssText="display:block;font-size:12px;font-weight:700;letter-spacing:.04em;color:#17365d;margin-bottom:8px";'
            . 'var sel=document.createElement("select");'
            . 'sel.id="zenxEliteDeliverySelect";'
            . 'sel.style.cssText="width:100%;max-width:100%;padding:10px 14px;border:1px solid #9db8cc;border-radius:999px;background:#fff;box-sizing:border-box";'
            . 'sel.name="zenx_elite_delivery_location";'
            . 'opts.forEach(function(o){var op=document.createElement("option");'
            . 'op.value=o[0];op.textContent=o[1];'
            . 'if(o[0]===cur)op.selected=true;sel.appendChild(op);});'
            . 'div.appendChild(lab);div.appendChild(sel);'
            . 'div.dataset.placement=placement;'
            . 'renderTerminal(div,cur);'
            . 'if(anchor.tagName==="TR"){'
            . 'var tr=document.createElement("tr");'
            . 'var td=document.createElement("td");'
            . 'td.colSpan=anchor.children.length||2;td.appendChild(div);'
            . 'tr.appendChild(td);'
            . 'anchor.parentNode.insertBefore(tr,'
            . 'after?anchor.nextSibling:anchor);}'
            . 'else if(after){anchor.parentNode.insertBefore(div,anchor.nextSibling);}'
            . 'else{anchor.parentNode.insertBefore(div,anchor);}'
            . 'sel.addEventListener("change",function(){'
            . 'document.cookie="zenx_elite_delivery_location="'
            . '+encodeURIComponent(sel.value)'
            . ' +"; path=/; max-age=2592000; SameSite=Lax";'
            . 'var form=sel.closest("form")'
            . '||document.querySelector("form[name=estimator]")'
            . '||document.querySelector("#seQuoteResults")'
            . '&&document.querySelector("#seQuoteResults").closest("form");'
            . 'var est=document.querySelector("input[name=postcode]");'
            . 'if(est&&est.form){est.form.submit();}'
            . 'else{window.location.reload();}});}'
            . 'if(window.__zenxEliteLabelClean){'
            . 'window.__zenxEliteLabelClean();return;}'
            . 'window.__zenxEliteLabelClean=clean;'
            . ($defer
                ? 'if(document.readyState==="loading"){'
                    . 'document.addEventListener("DOMContentLoaded",clean);}'
                    . 'else{clean();}'
                : 'clean();'
                    . 'if(document.readyState==="loading"){'
                    . 'document.addEventListener("DOMContentLoaded",clean);}')
            . 'var t;new MutationObserver(function(){clearTimeout(t);'
            . 't=setTimeout(clean,50);})'
            . '.observe(document.documentElement,{childList:true,subtree:true});'
            . '})();</script>';
    }
}
