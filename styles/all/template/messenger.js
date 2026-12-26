(function () {
	var root = document.getElementById('jauntym-mess');
	if (!root) { return; }

	var AJAX  = root.getAttribute('data-ajax');
	try { var _u=document.createElement('a'); _u.href=AJAX; AJAX=_u.pathname + (_u.search||''); } catch(e){}
	var SID = root.getAttribute('data-sid') || '';
	var TOKEN = root.getAttribute('data-token');
	var ME    = parseInt(root.getAttribute('data-me'), 10);
	var POLL  = parseInt(root.getAttribute('data-poll'), 10) || 15000;
	var MINSEARCH = parseInt(root.getAttribute('data-minsearch'), 10) || 2;
	var TYPING_ON = root.getAttribute('data-typing') === '1';

	function lng(k){ return root.getAttribute('data-l-' + k) || ''; }
	var LANG = {
		seen:lng('seen'), sent:lng('sent'), online:lng('online'),
		none:lng('none'), empty:lng('empty'), older:lng('older'),
		people:lng('people'), typing:lng('typing'), menu:lng('menu'),
		block:lng('block'), unblock:lng('unblock'), hide:lng('hide'),
		cdel:lng('cdel'), cblock:lng('cblock'), del:lng('del'),
		you:lng('you'), generic:lng('generic'), back:lng('back'),
		hidden:lng('hidden'), nohidden:lng('nohidden'), backlist:lng('backlist'), more:lng('more'), max:lng('max')
	};

	var convListEl = document.getElementById('jauntym-convlist');
	var threadEl   = document.getElementById('jauntym-thread');
	var headEl     = document.getElementById('jauntym-head');
	var paneEl     = document.getElementById('jauntym-pane');
	var placeEl    = document.getElementById('jauntym-placeholder');
	var inputEl    = document.getElementById('jauntym-input');
	var sendBtn    = document.getElementById('jauntym-send');

	/* newest: the newest message id the server has returned for the open thread (not counting
	   the member's own sends), used to tell when more new messages arrived than one page holds */
	var current = { convId:0, pendingUser:0, partner:null, oldest:0, newest:0, lastReadId:0, readTime:'', typing:false };
	var allConvs = [];
	var lastTypingPing = 0;
	/* Answers can arrive out of order. Each kind of request is numbered and only the answer
	   to the latest one is used. */
	var listSeq = 0, pollSeq = 0, searchSeq = 0;
	var sending = false, loadingOlder = false;
	/* the list shows either the member's conversations or the ones they have hidden */
	var LIST_STEP = 60, listLimit = LIST_STEP, showHidden = false, listMore = false, hiddenCount = 0;

	/* safe in element content and in quoted attributes */
	function esc(s){ var d=document.createElement('div'); d.textContent=(s==null?'':s); return d.innerHTML.replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }
	/* first letters of the first two words that start with a letter or digit ("Tom & Jerry" -> "TJ") */
	var WORDCHAR; try { WORDCHAR=new RegExp('^[\\p{L}\\p{N}]','u'); } catch(e) { WORDCHAR=/^[0-9A-Za-z\u00C0-\uFFFF]/; }
	function initials(name){ var p=(name||'').trim().split(/\s+/).filter(function(w){ return WORDCHAR.test(w); }); if(!p.length){ p=[(name||'?').trim()||'?']; } return (p[0].charAt(0)+(p[1]?p[1].charAt(0):'')).toUpperCase(); }
	function avatar(html, name, small){
		var cls='jauntym-av'+(small?' s':'');
		if (html && html.indexOf('<img')!==-1){ return '<span class="'+cls+'">'+html+'</span>'; }
		var hue=0; for (var i=0;i<(name||'').length;i++){ hue=(hue+name.charCodeAt(i)*7)%360; }
		return '<span class="'+cls+'" style="background:hsl('+hue+',42%,55%)">'+esc(initials(name))+'</span>';
	}

	/* actions that change state: always POST, always with the CSRF token */
	var WRITE={send:1,start:1,typing:1,read:1,delete_message:1,block:1,unblock:1,hide:1,unhide:1};

	function api(action, params, method){
		params=params||{};
		method=method||'GET';
		if(WRITE[action]){ method='POST'; params.hash=TOKEN; }
		var url=AJAX+(AJAX.indexOf('?')===-1?'?':'&')+'action='+encodeURIComponent(action);
		if(SID){ url+='&sid='+encodeURIComponent(SID); }
		var opts={method:method,headers:{'X-Requested-With':'XMLHttpRequest'},credentials:'same-origin'};
		if (method==='GET'){ for (var k in params){ if(params.hasOwnProperty(k)){ url+='&'+k+'='+encodeURIComponent(params[k]); } } }
		else { var b=[]; for (var p in params){ if(params.hasOwnProperty(p)){ b.push(encodeURIComponent(p)+'='+encodeURIComponent(params[p])); } } opts.body=b.join('&'); opts.headers['Content-Type']='application/x-www-form-urlencoded'; }
		return fetch(url,opts).then(function(r){ return r.json(); }).catch(function(){ return {ok:false,error:LANG.generic}; });
	}

	/* conversation list */
	function loadConversations(){
		var seq=++listSeq, hidden=showHidden;
		var params={limit:listLimit}; if(hidden){ params.hidden=1; }
		api('conversations',params).then(function(res){
			if(!res||!res.ok||seq!==listSeq||hidden!==showHidden){return;}
			allConvs=res.conversations||[]; listMore=!!res.has_more; hiddenCount=res.hidden_count||0;
			setBadges(res.unread_total||0);
			/* nothing left to restore: go back to the conversations */
			if(showHidden && !hiddenCount){ setListView(false); return; }
			renderConvList(filterConvs());
		});
	}
	/* keep the unread badges in the navigation bar and on the dock button up to date */
	function setBadges(n){
		var els=document.querySelectorAll('.jauntym-nav-badge, #jauntymfab-badge');
		for(var i=0;i<els.length;i++){ els[i].textContent=(n>99 && LANG.max)?LANG.max:n; els[i].style.display=n>0?'':'none'; }
	}
	function setListView(hidden){
		showHidden=hidden; listLimit=LIST_STEP; allConvs=[]; listMore=false;
		convListEl.innerHTML=''; loadConversations();
	}
	function filterConvs(){
		var v=(document.getElementById('jauntym-search-conv').value||'').toLowerCase();
		return v ? allConvs.filter(function(c){ return c.name.toLowerCase().indexOf(v)!==-1; }) : allConvs;
	}
	function listButton(act, label){
		return '<button type="button" class="jauntym-listbtn" data-list="'+act+'">'+esc(label)+'</button>';
	}
	function renderConvList(list){
		var html=showHidden ? listButton('back',LANG.backlist) : '';
		if(!list.length){ html+='<div class="jauntym-empty" style="height:auto;padding:30px 18px">'+esc(showHidden?LANG.nohidden:LANG.none)+'</div>'; }
		for (var i=0;i<list.length;i++){
			var c=list[i];
			var snip=(c.snippet_mine?'<span style="color:#999">'+esc(LANG.you)+' </span>':'')+esc(c.snippet);
			html+='<div class="jauntym-conv'+(c.conv_id===current.convId?' jauntym-active':'')+(c.unread>0?' jauntym-unread':'')+'" data-conv="'+c.conv_id+'">'
				+avatar(c.avatar,c.name,false)
				+'<div class="jauntym-meta"><div class="jauntym-row1"><span class="jauntym-name">'+esc(c.name)+'</span><span class="jauntym-time">'+esc(c.time)+'</span></div>'
				+'<div class="jauntym-snippet">'+snip+'</div></div>'
				+(c.unread>0?'<span class="jauntym-badge">'+c.unread+'</span>':'')+'</div>';
		}
		if(listMore){ html+=listButton('more',LANG.more); }
		/* hidden conversations can always be brought back from here */
		if(!showHidden && hiddenCount>0){ html+=listButton('hidden',LANG.hidden.replace('%d',hiddenCount)); }
		convListEl.innerHTML=html;
	}
	/* one delegated handler for the rows and buttons of the list */
	convListEl.addEventListener('click', function(e){
		var t=e.target; if(!t.closest){ return; }
		var btn=t.closest('.jauntym-listbtn');
		if(btn){
			var act=btn.getAttribute('data-list');
			if(act==='more'){ listLimit+=LIST_STEP; loadConversations(); }
			else { setListView(act==='hidden'); }
			return;
		}
		var row=t.closest('.jauntym-conv'); if(!row){ return; }
		var convId=parseInt(row.getAttribute('data-conv'),10);
		if(showHidden){ restoreConversation(convId); } else { openConversation(convId); }
	});
	/* bring a hidden conversation back into the list and open it */
	function restoreConversation(convId){
		api('unhide',{conv_id:convId}).then(function(res){
			if(!res||!res.ok){ alert(res&&res.error?res.error:LANG.generic); return; }
			showHidden=false; listLimit=LIST_STEP;
			openConversation(convId); loadConversations();
		});
	}

	/* open thread */
	function openConversation(convId){
		current.convId=convId; current.pendingUser=0; current.oldest=0; current.newest=0; loadingOlder=false;
		placeEl.classList.add('jauntym-hidden'); paneEl.classList.remove('jauntym-hidden'); root.classList.add('jauntym-show-thread');
		threadEl.innerHTML=''; fetchMessages(0,true); highlightActive();
	}
	function highlightActive(){
		var nodes=convListEl.querySelectorAll('.jauntym-conv');
		for (var i=0;i<nodes.length;i++){
			var id=parseInt(nodes[i].getAttribute('data-conv'),10);
			nodes[i].classList.toggle('jauntym-active',id===current.convId);
			if(id===current.convId){ nodes[i].classList.remove('jauntym-unread'); var b=nodes[i].querySelector('.jauntym-badge'); if(b){b.remove();} }
		}
	}
	function closePane(){
		paneEl.classList.add('jauntym-hidden'); placeEl.classList.remove('jauntym-hidden'); root.classList.remove('jauntym-show-thread');
		current.convId=0; current.partner=null; current.pendingUser=0;
		headEl.innerHTML=''; threadEl.innerHTML='';
	}
	function fetchMessages(before, scrollBottom){
		var convId=current.convId;
		var params={conv_id:convId}; if(before){ if(loadingOlder){ return; } loadingOlder=true; params.before=before; }
		api('messages',params).then(function(res){
			if(before && convId===current.convId){ loadingOlder=false; }
			/* an answer for a conversation the member has since left is dropped */
			if(convId!==current.convId){ return; }
			if(!res||!res.ok){
				if(res&&res.error){alert(res.error);}
				/* the conversation could not be opened: go back to the placeholder */
				if(!before){ closePane(); highlightActive(); }
				return;
			}
			if(res.conv_id!==current.convId){ return; }
			current.partner=res.partner; current.lastReadId=res.partner_read_id||0; current.readTime=res.partner_read_time||''; current.typing=!!res.partner_typing;
			renderHead(res.partner);
			/* older messages only fit if the thread still starts where it did when they were asked for */
			if(before){ if(before===current.oldest){ prependMessages(res.messages,res.has_more); } }
			else { renderThread(res.messages,res.has_more,scrollBottom); markRead(res); }
		});
	}

	/* 'messages' is read-only. Once unread messages are on screen, mark them read with a POST,
	   only up to the newest message shown, so anything arriving meanwhile stays unread. */
	function markRead(res){
		if(!res || !(res.unread>0) || !res.messages.length || document.visibilityState==='hidden'){ return; }
		var upto=res.messages[res.messages.length-1].msg_id;
		api('read',{conv_id:res.conv_id,upto:upto}).then(function(){ loadConversations(); });
	}

	function renderHead(p){
		/* the header is redrawn on every refresh: an options menu the member has open stays open */
		var menuOpen=!!headEl.querySelector('.jauntym-menu');
		if(!p){ headEl.innerHTML=''; return; }
		var sub;
		if(current.typing){ sub='<span class="jauntym-hsub typing">'+esc(LANG.typing)+'</span>'; }
		else if(p.online){ sub='<span class="jauntym-hsub"><span class="jauntym-dot on"></span>'+esc(LANG.online)+'</span>'; }
		else { sub='<span class="jauntym-hsub"><span class="jauntym-dot"></span>'+esc(p.last_seen||'')+'</span>'; }
		headEl.innerHTML=backButton()+avatar(p.avatar,p.name,false)
			+'<div style="flex:1;min-width:0"><div class="jauntym-hname">'+esc(p.name)+'</div>'+sub+'</div>'
			+'<button type="button" class="jauntym-kebab" id="jauntym-kebab" aria-label="'+esc(LANG.menu)+'"><i class="icon fa-ellipsis-v" aria-hidden="true"></i></button>';
		var kb=document.getElementById('jauntym-kebab'); if(kb){ kb.addEventListener('click', toggleMenu); }
		bindBack();
		if(menuOpen){ openMenu(); }
	}
	/* On narrow screens the list is hidden while the pane is open: this goes back to it. */
	function backButton(){
		return '<button type="button" class="jauntym-kebab jauntym-back" id="jauntym-back" aria-label="'+esc(LANG.back)+'"><i class="icon fa-chevron-left" aria-hidden="true"></i></button>';
	}
	function bindBack(){
		var bk=document.getElementById('jauntym-back'); if(bk){ bk.addEventListener('click', function(){ closePane(); highlightActive(); }); }
	}

	function toggleMenu(e){
		e.stopPropagation();
		var ex=headEl.querySelector('.jauntym-menu'); if(ex){ ex.remove(); return; }
		openMenu();
	}
	function openMenu(){
		var p=current.partner; if(!p){ return; }
		var menu=document.createElement('div'); menu.className='jauntym-menu';
		var blockLabel=p.i_blocked?LANG.unblock:LANG.block;
		menu.innerHTML='<button type="button" data-act="hide">'+esc(LANG.hide)+'</button>'
			+'<button type="button" class="danger" data-act="block">'+esc(blockLabel)+'</button>';
		headEl.appendChild(menu);
		menu.querySelector('[data-act="hide"]').addEventListener('click', function(){ hideConv(); });
		menu.querySelector('[data-act="block"]').addEventListener('click', function(){ toggleBlock(p); });
	}
	document.addEventListener('click', function(){ var m=headEl.querySelector('.jauntym-menu'); if(m){ m.remove(); } });

	function hideConv(){
		var convId=current.convId;
		if(!convId){return;}
		api('hide',{conv_id:convId}).then(function(res){
			if(!res||!res.ok){ alert(res&&res.error?res.error:LANG.generic); return; }
			/* only close the pane if that conversation is still the one on screen */
			if(current.convId===convId){ closePane(); }
			loadConversations();
		});
	}
	function toggleBlock(p){
		var act=p.i_blocked?'unblock':'block';
		if(act==='block' && !confirm(LANG.cblock)){ return; }
		api(act,{user_id:p.user_id}).then(function(res){
			if(!res||!res.ok){ alert(res&&res.error?res.error:LANG.generic); return; }
			p.i_blocked=res.blocked;
			if(current.partner && current.partner.user_id===p.user_id){ current.partner.i_blocked=res.blocked; } var m=headEl.querySelector('.jauntym-menu'); if(m){m.remove();}
		});
	}

	function bubbleHtml(m){
		var del=(m.mine && !m.deleted)?'<button type="button" class="jauntym-del" data-del="'+m.msg_id+'" title="'+esc(LANG.del)+'"><i class="icon fa-trash-o" aria-hidden="true"></i></button>':'';
		return '<div class="jauntym-line '+(m.mine?'me':'them')+'" data-mid="'+m.msg_id+'">'+del+'<div class="jauntym-bub">'+m.html+'</div></div>';
	}
	/* An image that finishes loading makes the thread taller. If the member was at the newest
	   message, stay there ('load' does not bubble, so it is caught on the way down). */
	var pinned=true;
	threadEl.addEventListener('scroll', function(){ pinned=(threadEl.scrollHeight-threadEl.scrollTop-threadEl.clientHeight)<60; });
	threadEl.addEventListener('load', function(){ if(pinned && current.convId){ threadEl.scrollTop=threadEl.scrollHeight; } }, true);

	/* one delegated handler, so lines added or replaced later need no binding */
	threadEl.addEventListener('click', function(e){
		var t=e.target;
		var del=t.closest ? t.closest('.jauntym-del') : null;
		if(del){ delMessage(parseInt(del.getAttribute('data-del'),10)); return; }
		if(t.closest && t.closest('#jauntym-older')){ fetchMessages(current.oldest,false); }
	});
	function renderThread(messages, hasMore, scrollBottom){
		var html=hasMore?'<button type="button" class="jauntym-loadmore" id="jauntym-older">'+esc(LANG.older)+'</button>':'';
		if(!messages.length){ html+='<div class="jauntym-empty" style="height:auto">'+esc(LANG.empty)+'</div>'; }
		for(var i=0;i<messages.length;i++){ html+=bubbleHtml(messages[i]); }
		threadEl.innerHTML=html;
		if(messages.length){ current.oldest=messages[0].msg_id; current.newest=Math.max(current.newest,messages[messages.length-1].msg_id); }
		applyReceipt();
		if(scrollBottom){ threadEl.scrollTop=threadEl.scrollHeight; }
	}

	function lineId(el){ return parseInt(el.getAttribute('data-mid'),10); }
	/* Put a message at its place by id. Returns false if it is already on screen. The member's
	   own message is drawn as soon as it is sent, so a message from the other member that the
	   page has not fetched yet can belong before it. */
	function insertLine(m){
		if(threadEl.querySelector('.jauntym-line[data-mid="'+m.msg_id+'"]')){ return false; }
		var lines=threadEl.querySelectorAll('.jauntym-line');
		for(var j=0;j<lines.length;j++){
			if(lineId(lines[j])>m.msg_id){ lines[j].insertAdjacentHTML('beforebegin',bubbleHtml(m)); return true; }
		}
		threadEl.insertAdjacentHTML('beforeend',bubbleHtml(m));
		return true;
	}

	/* Bring the open thread up to date by message id: add every returned message that is not
	   on screen yet at its place, swap in the placeholder for deleted ones, and keep any older
	   history the member has loaded. */
	function mergeLatest(res, atBottom){
		var msgs=res.messages||[];
		if(!msgs.length){ return; }
		var lines=threadEl.querySelectorAll('.jauntym-line');
		var newestRes=msgs[msgs.length-1].msg_id;
		/* nothing shown yet, or more new messages arrived than one page holds (a gap): redraw
		   the newest page, keeping the member's own messages sent after this answer was made */
		if(!lines.length || (res.has_more && msgs[0].msg_id>current.newest)){
			var tail=[];
			for(var t=0;t<lines.length;t++){ if(lineId(lines[t])>newestRes){ tail.push(lines[t].outerHTML); } }
			renderThread(msgs,res.has_more,atBottom);
			if(tail.length){ threadEl.insertAdjacentHTML('beforeend',tail.join('')); applyReceipt(); if(atBottom){ threadEl.scrollTop=threadEl.scrollHeight; } }
			return;
		}
		var added=false;
		for(var i=0;i<msgs.length;i++){
			var m=msgs[i];
			var el=threadEl.querySelector('.jauntym-line[data-mid="'+m.msg_id+'"]');
			if(el){ if(m.deleted && !el.querySelector('.jauntym-deleted')){ el.outerHTML=bubbleHtml(m); } }
			else if(insertLine(m)){ added=true; }
		}
		current.newest=Math.max(current.newest,newestRes);
		/* older messages on screen that have been deleted since they were loaded */
		var gone=res.deleted_ids||[];
		for(var g=0;g<gone.length;g++){
			var old=threadEl.querySelector('.jauntym-line[data-mid="'+gone[g]+'"]');
			if(old && !old.querySelector('.jauntym-deleted')){ old.outerHTML=bubbleHtml({msg_id:gone[g],mine:old.classList.contains('me'),deleted:true,html:res.deleted_html}); }
		}
		/* If the thread now starts with the first message of this answer (a new conversation in
		   which both members wrote at once), the answer says whether older messages exist. */
		var first=threadEl.querySelector('.jauntym-line');
		if(first && lineId(first)===msgs[0].msg_id){
			current.oldest=msgs[0].msg_id;
			var olderBtn=threadEl.querySelector('#jauntym-older');
			if(res.has_more && !olderBtn){ threadEl.insertAdjacentHTML('afterbegin','<button type="button" class="jauntym-loadmore" id="jauntym-older">'+esc(LANG.older)+'</button>'); }
			else if(!res.has_more && olderBtn){ olderBtn.remove(); }
		}
		applyReceipt();
		if(added && atBottom){ threadEl.scrollTop=threadEl.scrollHeight; }
	}
	function prependMessages(messages, hasMore){
		var keepH=threadEl.scrollHeight, keepT=threadEl.scrollTop;
		var older=threadEl.querySelector('#jauntym-older'); if(older){ older.remove(); }
		var frag=hasMore?'<button type="button" class="jauntym-loadmore" id="jauntym-older">'+esc(LANG.older)+'</button>':'';
		for(var i=0;i<messages.length;i++){
			if(!threadEl.querySelector('.jauntym-line[data-mid="'+messages[i].msg_id+'"]')){ frag+=bubbleHtml(messages[i]); }
		}
		threadEl.insertAdjacentHTML('afterbegin',frag);
		if(messages.length){ current.oldest=messages[0].msg_id; }
		threadEl.scrollTop=threadEl.scrollHeight-keepH+keepT;
	}
	function delMessage(mid){
		if(!confirm(LANG.cdel)){ return; }
		api('delete_message',{msg_id:mid}).then(function(res){
			if(!res||!res.ok){ alert(res&&res.error?res.error:LANG.generic); return; }
			var el=threadEl.querySelector('.jauntym-line[data-mid="'+res.msg_id+'"]');
			if(el){ el.outerHTML=bubbleHtml({msg_id:res.msg_id,mine:true,deleted:true,html:res.html}); applyReceipt(); }
			loadConversations();
		});
	}
	function applyReceipt(){
		var old=threadEl.querySelector('.jauntym-receipt'); if(old){ old.remove(); }
		var mine=threadEl.querySelectorAll('.jauntym-line.me'); if(!mine.length){ return; }
		var last=mine[mine.length-1]; var mid=parseInt(last.getAttribute('data-mid'),10);
		var label=(current.lastReadId>=mid && current.readTime)?(LANG.seen+' '+current.readTime):LANG.sent;
		var div=document.createElement('div'); div.className='jauntym-receipt'; div.textContent=label;
		last.insertAdjacentElement('afterend',div);
	}

	/* sending */
	function send(){
		if(!inputEl){return;}
		var text=inputEl.value.replace(/\s+$/,'');
		/* one message at a time: Enter pressed twice must not send it twice */
		if(sending || !text || (!current.convId && !current.pendingUser)){ return; }
		sending=true; sendBtn.disabled=true;
		var params={text:text,conv_id:current.convId||0};
		var sentFrom=current.convId, sentTo=current.pendingUser;
		if(!current.convId && current.pendingUser){ params.to_user=current.pendingUser; }
		api('send',params).then(function(res){
			sending=false; sendBtn.disabled=false;
			if(!res||!res.ok){ alert(res&&res.error?res.error:LANG.generic); return; }
			/* remove what was sent, keeping anything typed after it */
			inputEl.value=(inputEl.value.indexOf(text)===0) ? inputEl.value.slice(text.length).replace(/^\s+/,'') : '';
			autoGrow();
			/* the member opened another conversation while this one was sending */
			if(current.convId!==sentFrom || current.pendingUser!==sentTo){ loadConversations(); return; }
			if(!current.convId){ current.convId=res.conv_id; current.pendingUser=0; }
			var empty=threadEl.querySelector('.jauntym-empty'); if(empty){ empty.remove(); }
			insertLine(res.message);
			applyReceipt();
			threadEl.scrollTop=threadEl.scrollHeight;
			/* fetch at once, so a message the other member sent meanwhile appears now */
			poll();
		});
	}

	/* typing ping */
	function pingTyping(){
		if(!TYPING_ON || !current.convId){ return; }
		var now=Date.now();
		if(now-lastTypingPing < 3000){ return; }
		lastTypingPing=now;
		api('typing',{conv_id:current.convId});
	}

	/* new message / user search */
	function startNew(){
		current.convId=0; current.pendingUser=0; current.partner=null;
		placeEl.classList.add('jauntym-hidden'); paneEl.classList.remove('jauntym-hidden'); root.classList.add('jauntym-show-thread');
		var q=document.createElement('input');
		q.type='text'; q.id='jauntym-userq'; q.placeholder=LANG.people;
		q.style.cssText='flex:1;padding:8px 12px;border:1px solid rgba(0,0,0,.15);border-radius:8px;outline:none;font-size:14px';
		headEl.innerHTML=backButton(); headEl.appendChild(q); bindBack();
		threadEl.innerHTML='<div id="jauntym-results" style="display:flex;flex-direction:column;gap:2px"></div>';
		q.focus();
		var t; q.addEventListener('input', function(){ clearTimeout(t); var v=this.value; t=setTimeout(function(){ searchUsers(v); },220); });
	}
	function searchUsers(q){
		var box=document.getElementById('jauntym-results'); if(!box){ return; }
		var seq=++searchSeq;
		if(!q || q.trim().length<MINSEARCH){ box.innerHTML=''; return; }
		api('search_users',{q:q}).then(function(res){
			if(!res||!res.ok||seq!==searchSeq){ return; }
			var html='';
			for(var i=0;i<res.users.length;i++){ var u=res.users[i];
				html+='<div class="jauntym-conv" data-uid="'+u.user_id+'" style="border-radius:8px">'+avatar(u.avatar,u.name,true)
					+'<div class="jauntym-meta" style="display:flex;align-items:center"><span class="jauntym-name">'+esc(u.name)+'</span></div></div>';
			}
			box.innerHTML=html;
			var nodes=box.querySelectorAll('[data-uid]');
			for(var n=0;n<nodes.length;n++){ nodes[n].addEventListener('click', function(){ pickUser(parseInt(this.getAttribute('data-uid'),10)); }); }
		});
	}
	function pickUser(uid){
		api('start',{user_id:uid}).then(function(res){
			if(!res||!res.ok){ alert(res&&res.error?res.error:LANG.generic); return; }
			/* starting a conversation brings it back if it was hidden */
			showHidden=false; listLimit=LIST_STEP;
			loadConversations(); openConversation(res.conv_id); inputEl.focus();
		});
	}

	function autoGrow(){ if(!inputEl){return;} inputEl.style.height='auto'; inputEl.style.height=Math.min(inputEl.scrollHeight,120)+'px'; }

	function poll(){
		/* a tab in the background does not poll; it catches up when it is shown again */
		if(document.visibilityState==='hidden'){ return; }
		if(current.convId){
			var seq=++pollSeq;
			/* 'from' is the oldest message on screen, so the answer can name older ones deleted since */
			var params={conv_id:current.convId}; if(current.oldest){ params.from=current.oldest; }
			api('messages',params).then(function(res){
				if(!res||!res.ok||seq!==pollSeq){ return; }
				/* the member opened another conversation while this poll was under way */
				if(res.conv_id!==current.convId){ return; }
				current.partner=res.partner; current.lastReadId=res.partner_read_id||0; current.readTime=res.partner_read_time||''; current.typing=!!res.partner_typing;
				renderHead(res.partner);
				var atBottom=(threadEl.scrollHeight-threadEl.scrollTop-threadEl.clientHeight)<60;
				mergeLatest(res,atBottom);
				markRead(res);
			});
		}
		loadConversations();
	}

	var _newBtn=document.getElementById('jauntym-new'); if(_newBtn){_newBtn.addEventListener('click', startNew);}
	if(sendBtn){sendBtn.addEventListener('click', send);}
	if(inputEl){inputEl.addEventListener('input', function(){ autoGrow(); pingTyping(); });}
	/* Enter sends, but not while an input method is still composing the text */
	if(inputEl){inputEl.addEventListener('keydown', function(e){ if(e.key==='Enter' && !e.shiftKey && !e.isComposing && e.keyCode!==229){ e.preventDefault(); send(); } });}
	document.getElementById('jauntym-search-conv').addEventListener('input', function(){ renderConvList(filterConvs()); });

	loadConversations();
	setInterval(poll, POLL);
	window.addEventListener('focus', poll);
	document.addEventListener('visibilitychange', poll);
	var deep=location.search.match(/[?&]c=(\d+)/);
	if(deep){ openConversation(parseInt(deep[1],10)); }
})();
