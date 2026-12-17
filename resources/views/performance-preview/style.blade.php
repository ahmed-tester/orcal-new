<style>
    *{box-sizing:border-box}
    body{margin:0;background:#f3f6fa;color:#182e42;font:16px/1.75 Tahoma,Arial,sans-serif;overflow-wrap:anywhere}
    main{width:min(980px,94%);margin:auto;padding:24px 0}
    nav,header,.status,summary,.reasons,.grants{display:flex;align-items:center;gap:10px}
    nav,header,.status{justify-content:space-between;flex-wrap:wrap}
    nav{margin-bottom:18px}
    button,a{font:inherit;font-size:14px;cursor:pointer;color:#12675f}
    button{padding:7px 14px;border-radius:9px;background:#e1f3ed;border:1px solid #b8e0d6}
    nav button{background:#163b54;color:white;margin-inline-start:12px;border:0}
    header{background:linear-gradient(120deg,#18405c,#11324c 65%,#104b52);padding:clamp(18px,4vw,36px);border-radius:20px;color:white}
    header span,.period,.stats{color:#d6eae9;font-size:14px}
    h1,h3,dl,dd{margin:0}
    h1{font-size:clamp(24px,4vw,34px)}
    h3{font-size:16px;margin-block:16px 5px}
    .stats{display:grid;grid-template-columns:repeat(3,1fr);width:100%;border-top:1px solid #ffffff38;padding-top:16px;margin-top:14px;gap:10px}
    .stats b{display:block;font-size:21px;color:white}
    p,small,footer{color:#506479;font-size:14px;display:block}
    footer{text-align:center;margin-top:22px}
    .question{background:white;border:1px solid #dce5ed;border-radius:15px;margin-top:10px}
    .question[open]{border-color:#7abdb2;box-shadow:0 5px 16px #14355008}
    summary{cursor:pointer;padding:15px 18px;font-weight:bold;list-style:none}
    summary::-webkit-details-marker{display:none}
    summary:before{content:'+';color:#067567;min-width:22px;font:24px/1 Arial}
    details[open]>summary:before{content:'−'}
    summary b,.reasons b,.grants span{background:#e6f5f1;color:#106357;border-radius:8px;padding:3px 10px;font-size:13px}
    summary b{margin-inline-start:auto;white-space:nowrap;font-size:15px}
    summary b.off,.grants span{color:#566477;background:#edf1f6}
    section{border-top:1px solid #e3eaf0;padding:16px 20px}
    article{margin:10px 0;border:1px solid #e1e8ef;border-inline-start:4px solid #48a59a;border-radius:10px;padding:14px}
    .reasons,.grants{flex-wrap:wrap;margin:6px 0;font-size:13px;color:#617489}
    .metrics{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,145px),1fr));gap:8px;margin:10px 0}
    .metrics div{background:#f4f7fa;padding:8px 12px;border-radius:8px}
    dt{font-size:13px;color:#52657b}
    dd{font-weight:bold}
    .records summary{font-size:14px;color:#0b6960;padding:5px 0}
    .record,.status{border-top:1px solid #e4ebf0;padding:8px 0}
    :focus-visible{outline:3px solid #1f83bc;outline-offset:2px}
    @media(max-width:560px){body{font-size:14px}.stats b{font-size:16px}.stats{font-size:12px}section,summary,article{padding:11px}.metrics{grid-template-columns:repeat(2,minmax(0,1fr))}summary{gap:4px}summary b{font-size:12px}}
    @media print{body{background:white;font-size:12px}main{width:100%;padding:0}nav div,button,details:not([open]){display:none}header,header span,.stats,.stats b,.period{background:white;color:#182e42}article,.record,summary{break-inside:avoid}summary:before{display:none}}
</style>
