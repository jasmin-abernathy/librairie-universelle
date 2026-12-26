(() => {
    'use strict';
    const template=document.getElementById('book-template');
    const target=document.getElementById('book-pages');
    const status=document.getElementById('render-status');
    const button=document.getElementById('print-button');
    const reviewed=document.getElementById('preview-reviewed');
    const audit=document.getElementById('preview-audit');
    const reviewStatus=document.getElementById('preview-review-status');
    const bookelisHandoff=document.getElementById('bookelis-cover-handoff');
    const bookelisPages=document.getElementById('bookelis-real-pages');
    const bookelisTransferPages=document.getElementById('bookelis-transfer-page-count');
    const copyPages=document.getElementById('bookelis-copy-pages');
    const copySummary=document.getElementById('bookelis-copy-summary');
    const copyFeedback=document.getElementById('bookelis-copy-feedback');
    const transferFormat=document.getElementById('bookelis-transfer-format');
    const transferBinding=document.getElementById('bookelis-transfer-binding');
    let actualPages=0;
    const copyBookelisText=async (value,success)=>{
        if(!value || !copyFeedback)return;
        try {
            if(!navigator.clipboard || !navigator.clipboard.writeText)throw Error('no clipboard');
            await navigator.clipboard.writeText(value);
            copyFeedback.textContent=success;
        } catch (_) {
            // Les navigateurs mobiles peuvent refuser l'accès au presse-papiers.
            window.prompt('Copiez ces informations :',value);
            copyFeedback.textContent='Sélectionnez puis copiez les informations dans la fenêtre.';
        }
    };
    if(copyPages)copyPages.addEventListener('click',()=>{
        if(!actualPages)return;
        copyBookelisText(String(actualPages),'Nombre de pages copié. Collez-le dans le champ « Nombre de pages » chez Bookelis.');
    });
    if(copySummary)copySummary.addEventListener('click',()=>{
        if(!actualPages)return;
        const summary=[
            'Informations pour le gabarit Bookelis',
            'Nombre de pages : '+actualPages,
            'Format du livre : '+(transferFormat?.textContent.trim()||'à vérifier'),
            'Type de couverture envisagé : '+(transferBinding?.textContent.trim()||'à choisir'),
            'Papier, couleur, pelliculage et commercialisation : à choisir chez Bookelis',
            'Source : Librairie universelle (contrôlez le nombre de pages du PDF enregistré)'
        ].join('\n');
        copyBookelisText(summary,'Récapitulatif copié. Vérifiez ensuite chaque option dans le générateur Bookelis.');
    });
    const corepMaxPages=Number(document.body.dataset.corepMaxPages||680);
    const isCorep=document.body.dataset.printProvider==='corep_metz';
    const isDropcom=document.body.dataset.printProvider==='dropcom_metz';
    let rendered=false,critical=false,corepOverLimit=false;
    const printReady=()=>{
        button.disabled=!rendered||critical||!reviewed.checked;
        if(bookelisHandoff)bookelisHandoff.hidden=button.disabled;
        reviewStatus.textContent=corepOverLimit
          ? 'Limite Corep Metz dépassée : plus de '+corepMaxPages+' pages recto-verso en A5, sur papier 80 g. Le bouton d’export est désactivé pour ce profil ; demandez un devis particulier ou répartissez le texte en plusieurs volumes.'
          :critical
          ? 'Certaines images ou pages ne sont pas fiables. Corrigez le manuscrit avant de produire le PDF.'
          :!rendered?'Pagination en cours…'
          :!reviewed.checked?'Examinez les pages puis cochez la confirmation pour exporter.'
          :'Vous pouvez utiliser « Enregistrer au format PDF ». Recontrôlez le fichier exporté.';
    };
    if(!template||!target||!status||!button||!reviewed||!audit||!window.Paged){
        if(status)status.textContent='Moteur de pagination indisponible : aucune impression ne peut être validée.';
        return;
    }
    const previewer=new window.Paged.Previewer();
    previewer.preview(template.content.cloneNode(true),[],target).then(flow=>{
        const pages=Number(flow.total||0);
        const pageEls=[...target.querySelectorAll('.pagedjs_page')];
        const missingImages=[...target.querySelectorAll('img')].filter(i=>!i.complete||i.naturalWidth===0);
        // Les débordements graphiques complexes nécessitent toujours une vérification visuelle.
        const emptyPageCount=pageEls.filter(p=>!p.textContent.trim()&&!p.querySelector('img,svg,canvas')).length;
        corepOverLimit=isCorep && pages>corepMaxPages;
        critical=pages<1||pageEls.length!==pages||missingImages.length>0||corepOverLimit;
        rendered=true;
        // Ne conserver que le nombre de pages et le profil, jamais le manuscrit.
        if (document.body.dataset.estimateMode!=='1' && !critical && pages > 0 && pages <= 5000) {
            try {
                localStorage.setItem('librairie:paper-preview-count:v1',JSON.stringify({
                    pages, provider:document.body.dataset.printProvider||'corep_metz',
                    trim:document.body.dataset.printTrim||'a5', paper:document.body.dataset.printStock||'offset80', at:Date.now()
                }));
            } catch (_) { /* Le PDF reste exportable si le stockage est désactivé. */ }
        }
        if(bookelisPages)bookelisPages.textContent=String(pages);
        actualPages=critical?0:pages;
        const dcPanel=document.getElementById('dropcom-preview-pricing');
        if(isDropcom&&dcPanel&&window.DropcomPricing){
            const qty=document.getElementById('dropcom-preview-quantity');
            const result=document.getElementById('dropcom-preview-estimate');
            const pricing=window.DropcomPricing,grid=pricing.fromElement(dcPanel);
            const update=()=>{result.textContent=document.body.dataset.printStock!=='offset80'?'Dropcom : papier à confirmer et à chiffrer sur devis.':critical?'Dropcom : estimation indisponible tant que la pagination contient des erreurs.':pricing.describe(pricing.estimate(grid,pages,qty.value));};
            qty.addEventListener('input',update);
            update();
        }
        if(bookelisTransferPages)bookelisTransferPages.textContent=String(pages);
        if(copyPages)copyPages.disabled=critical;
        if(copySummary)copySummary.disabled=critical;
        if (document.body.dataset.estimateMode==='1' && window.parent!==window) {
            // Uniquement les métadonnées nécessaires au simulateur : jamais le manuscrit.
            window.parent.postMessage({
                type:'librairie:paper-count',
                pages, provider:document.body.dataset.printProvider,
                trim:document.body.dataset.printTrim,
                request:document.body.dataset.estimateRequest,
                overLimit:corepOverLimit,
                critical:critical,
                missingImages:missingImages.length
            },window.location.origin);
        }
        const sheets=Math.ceil(pages/2);
        status.textContent=pages+' page'+(pages>1?'s':'')+' · '+sheets+
            ' feuille'+(sheets>1?'s':'')+' recto-verso';
        const points=[
            pages+' pages paginées par le générateur.',
            ...(isCorep ? [
                pages<=corepMaxPages
                  ? 'Corep Metz : '+pages+' pages sur '+corepMaxPages+' maximum en recto-verso A5, sur papier 80 g (340 feuilles au maximum).'
                  : 'Corep Metz : limite de '+corepMaxPages+' pages dépassée de '+(pages-corepMaxPages)+' page(s). Ce format de fabrication ne peut pas être validé en l’état.',
                'Corps du texte recomposé en 10,5 pt (conseillé : au moins 10 pt), avec 9 pt minimum pour les éléments secondaires. Vérifiez la lisibilité réelle à 100 % dans le PDF.'
            ] : []),
            ...(isDropcom ? [pages%2===0?'Dropcom : pagination paire.':'Dropcom : pagination impaire, ajoutez une page blanche avant de préparer le dossier.', 'Fichier intérieur attendu : 154 × 216 mm, sans traits de coupe ; vérifiez les dimensions du PDF enregistré.'] : []),
            missingImages.length?missingImages.length+' image(s) manquante(s) ou non décodée(s).':'Images du manuscrit chargées.',
            emptyPageCount+' page(s) sans contenu détecté : vérifiez les sauts de chapitre et le recto verso.',
            'Vérifiez le sommaire, les dernières lignes des pages et les ruptures de chapitre.',
            'Polices incorporées, PDF/X, fond perdu, dimensions définitives et BAT : à confirmer auprès de l’imprimeur.'
        ];
        audit.replaceChildren(...points.map(s=>{const li=document.createElement('li');li.textContent=s;return li;}));
        printReady();
    }).catch(()=>{
        if (document.body.dataset.estimateMode==='1' && window.parent!==window) {
            window.parent.postMessage({type:'librairie:paper-count',error:'La composition a échoué. Vérifiez le manuscrit et les images.',request:document.body.dataset.estimateRequest},window.location.origin);
        }
        status.textContent='La pagination a échoué : vérifiez le DOCX/ODT et ses illustrations.';
        audit.textContent='Impossible de vérifier les pages générées.';
        critical=true;
        printReady();
    });
    reviewed.addEventListener('change',printReady);
    button.addEventListener('click',()=>{if(!button.disabled)window.print();});
})();

