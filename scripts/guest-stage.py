"""Only the anonymous catalog and the customer price authorization are changed."""


def stage_guest(router: bytes) -> bytes:
    text = router.decode()
    def insert_once(anchor, replacement):
        nonlocal text
        if text.count(replacement) == 1:
            return
        if text.count(anchor) != 1:
            raise RuntimeError("Unexpected portal handler version")
        text = text.replace(anchor, replacement, 1)
    register = "if($p==='/api/register'&&$m==='POST')"
    module = "require_once dirname(__DIR__).'/lib/guest-catalog.php';"
    insert_once(register, "if($p==='/api/guest/catalog'&&$m==='GET'){"+module+"PartnerGuestCatalog::serve();}\n"+register)
    key = "$priceKey=trim((string)($it['price_key']??''));"
    deny = "fail('سفارش با قیمت عامل فروش فقط برای عاملین تأییدشده مجاز است',403);"
    test = "!PartnerGuestCatalog::agent($s['customers'][$ci]??[])"
    insert_once(key, key+"if($isCustomer&&in_array($priceKey,['sales_agent','agent'],true)){"+module+"if("+test+")"+deny+"}")
    final = "$o['purchase_items']=$purchaseItems;"
    insert_once(final, "if($isCustomer){"+module+"foreach($purchaseItems as $gpLine){if(in_array($gpLine['price_key']??'',['sales_agent','agent'],true)&&"+test+")"+deny+"}}"+final)
    return text.encode()
