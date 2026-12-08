var Xe=Object.defineProperty;var Ye=(a,e,t)=>e in a?Xe(a,e,{enumerable:!0,configurable:!0,writable:!0,value:t}):a[e]=t;var x=(a,e,t)=>Ye(a,typeof e!="symbol"?e+"":e,t);/**
 * @license
 * Copyright 2019 Google LLC
 * SPDX-License-Identifier: BSD-3-Clause
 */const ee=globalThis,he=ee.ShadowRoot&&(ee.ShadyCSS===void 0||ee.ShadyCSS.nativeShadow)&&"adoptedStyleSheets"in Document.prototype&&"replace"in CSSStyleSheet.prototype,fe=Symbol(),_e=new WeakMap;let He=class{constructor(e,t,s){if(this._$cssResult$=!0,s!==fe)throw Error("CSSResult is not constructable. Use `unsafeCSS` or `css` instead.");this.cssText=e,this.t=t}get styleSheet(){let e=this.o;const t=this.t;if(he&&e===void 0){const s=t!==void 0&&t.length===1;s&&(e=_e.get(t)),e===void 0&&((this.o=e=new CSSStyleSheet).replaceSync(this.cssText),s&&_e.set(t,e))}return e}toString(){return this.cssText}};const Qe=a=>new He(typeof a=="string"?a:a+"",void 0,fe),_=(a,...e)=>{const t=a.length===1?a[0]:e.reduce((s,i,r)=>s+(n=>{if(n._$cssResult$===!0)return n.cssText;if(typeof n=="number")return n;throw Error("Value passed to 'css' function must be a 'css' function result: "+n+". Use 'unsafeCSS' to pass non-literal values, but take care to ensure page security.")})(i)+a[r+1],a[0]);return new He(t,a,fe)},et=(a,e)=>{if(he)a.adoptedStyleSheets=e.map(t=>t instanceof CSSStyleSheet?t:t.styleSheet);else for(const t of e){const s=document.createElement("style"),i=ee.litNonce;i!==void 0&&s.setAttribute("nonce",i),s.textContent=t.cssText,a.appendChild(s)}},$e=he?a=>a:a=>a instanceof CSSStyleSheet?(e=>{let t="";for(const s of e.cssRules)t+=s.cssText;return Qe(t)})(a):a;/**
 * @license
 * Copyright 2017 Google LLC
 * SPDX-License-Identifier: BSD-3-Clause
 */const{is:tt,defineProperty:st,getOwnPropertyDescriptor:it,getOwnPropertyNames:at,getOwnPropertySymbols:rt,getPrototypeOf:nt}=Object,O=globalThis,ye=O.trustedTypes,ot=ye?ye.emptyScript:"",ae=O.reactiveElementPolyfillSupport,B=(a,e)=>a,de={toAttribute(a,e){switch(e){case Boolean:a=a?ot:null;break;case Object:case Array:a=a==null?a:JSON.stringify(a)}return a},fromAttribute(a,e){let t=a;switch(e){case Boolean:t=a!==null;break;case Number:t=a===null?null:Number(a);break;case Object:case Array:try{t=JSON.parse(a)}catch{t=null}}return t}},Le=(a,e)=>!tt(a,e),we={attribute:!0,type:String,converter:de,reflect:!1,useDefault:!1,hasChanged:Le};Symbol.metadata??(Symbol.metadata=Symbol("metadata")),O.litPropertyMetadata??(O.litPropertyMetadata=new WeakMap);let L=class extends HTMLElement{static addInitializer(e){this._$Ei(),(this.l??(this.l=[])).push(e)}static get observedAttributes(){return this.finalize(),this._$Eh&&[...this._$Eh.keys()]}static createProperty(e,t=we){if(t.state&&(t.attribute=!1),this._$Ei(),this.prototype.hasOwnProperty(e)&&((t=Object.create(t)).wrapped=!0),this.elementProperties.set(e,t),!t.noAccessor){const s=Symbol(),i=this.getPropertyDescriptor(e,s,t);i!==void 0&&st(this.prototype,e,i)}}static getPropertyDescriptor(e,t,s){const{get:i,set:r}=it(this.prototype,e)??{get(){return this[t]},set(n){this[t]=n}};return{get:i,set(n){const d=i==null?void 0:i.call(this);r==null||r.call(this,n),this.requestUpdate(e,d,s)},configurable:!0,enumerable:!0}}static getPropertyOptions(e){return this.elementProperties.get(e)??we}static _$Ei(){if(this.hasOwnProperty(B("elementProperties")))return;const e=nt(this);e.finalize(),e.l!==void 0&&(this.l=[...e.l]),this.elementProperties=new Map(e.elementProperties)}static finalize(){if(this.hasOwnProperty(B("finalized")))return;if(this.finalized=!0,this._$Ei(),this.hasOwnProperty(B("properties"))){const t=this.properties,s=[...at(t),...rt(t)];for(const i of s)this.createProperty(i,t[i])}const e=this[Symbol.metadata];if(e!==null){const t=litPropertyMetadata.get(e);if(t!==void 0)for(const[s,i]of t)this.elementProperties.set(s,i)}this._$Eh=new Map;for(const[t,s]of this.elementProperties){const i=this._$Eu(t,s);i!==void 0&&this._$Eh.set(i,t)}this.elementStyles=this.finalizeStyles(this.styles)}static finalizeStyles(e){const t=[];if(Array.isArray(e)){const s=new Set(e.flat(1/0).reverse());for(const i of s)t.unshift($e(i))}else e!==void 0&&t.push($e(e));return t}static _$Eu(e,t){const s=t.attribute;return s===!1?void 0:typeof s=="string"?s:typeof e=="string"?e.toLowerCase():void 0}constructor(){super(),this._$Ep=void 0,this.isUpdatePending=!1,this.hasUpdated=!1,this._$Em=null,this._$Ev()}_$Ev(){var e;this._$ES=new Promise(t=>this.enableUpdating=t),this._$AL=new Map,this._$E_(),this.requestUpdate(),(e=this.constructor.l)==null||e.forEach(t=>t(this))}addController(e){var t;(this._$EO??(this._$EO=new Set)).add(e),this.renderRoot!==void 0&&this.isConnected&&((t=e.hostConnected)==null||t.call(e))}removeController(e){var t;(t=this._$EO)==null||t.delete(e)}_$E_(){const e=new Map,t=this.constructor.elementProperties;for(const s of t.keys())this.hasOwnProperty(s)&&(e.set(s,this[s]),delete this[s]);e.size>0&&(this._$Ep=e)}createRenderRoot(){const e=this.shadowRoot??this.attachShadow(this.constructor.shadowRootOptions);return et(e,this.constructor.elementStyles),e}connectedCallback(){var e;this.renderRoot??(this.renderRoot=this.createRenderRoot()),this.enableUpdating(!0),(e=this._$EO)==null||e.forEach(t=>{var s;return(s=t.hostConnected)==null?void 0:s.call(t)})}enableUpdating(e){}disconnectedCallback(){var e;(e=this._$EO)==null||e.forEach(t=>{var s;return(s=t.hostDisconnected)==null?void 0:s.call(t)})}attributeChangedCallback(e,t,s){this._$AK(e,s)}_$ET(e,t){var r;const s=this.constructor.elementProperties.get(e),i=this.constructor._$Eu(e,s);if(i!==void 0&&s.reflect===!0){const n=(((r=s.converter)==null?void 0:r.toAttribute)!==void 0?s.converter:de).toAttribute(t,s.type);this._$Em=e,n==null?this.removeAttribute(i):this.setAttribute(i,n),this._$Em=null}}_$AK(e,t){var r,n;const s=this.constructor,i=s._$Eh.get(e);if(i!==void 0&&this._$Em!==i){const d=s.getPropertyOptions(i),o=typeof d.converter=="function"?{fromAttribute:d.converter}:((r=d.converter)==null?void 0:r.fromAttribute)!==void 0?d.converter:de;this._$Em=i;const h=o.fromAttribute(t,d.type);this[i]=h??((n=this._$Ej)==null?void 0:n.get(i))??h,this._$Em=null}}requestUpdate(e,t,s,i=!1,r){var n;if(e!==void 0){const d=this.constructor;if(i===!1&&(r=this[e]),s??(s=d.getPropertyOptions(e)),!((s.hasChanged??Le)(r,t)||s.useDefault&&s.reflect&&r===((n=this._$Ej)==null?void 0:n.get(e))&&!this.hasAttribute(d._$Eu(e,s))))return;this.C(e,t,s)}this.isUpdatePending===!1&&(this._$ES=this._$EP())}C(e,t,{useDefault:s,reflect:i,wrapped:r},n){s&&!(this._$Ej??(this._$Ej=new Map)).has(e)&&(this._$Ej.set(e,n??t??this[e]),r!==!0||n!==void 0)||(this._$AL.has(e)||(this.hasUpdated||s||(t=void 0),this._$AL.set(e,t)),i===!0&&this._$Em!==e&&(this._$Eq??(this._$Eq=new Set)).add(e))}async _$EP(){this.isUpdatePending=!0;try{await this._$ES}catch(t){Promise.reject(t)}const e=this.scheduleUpdate();return e!=null&&await e,!this.isUpdatePending}scheduleUpdate(){return this.performUpdate()}performUpdate(){var s;if(!this.isUpdatePending)return;if(!this.hasUpdated){if(this.renderRoot??(this.renderRoot=this.createRenderRoot()),this._$Ep){for(const[r,n]of this._$Ep)this[r]=n;this._$Ep=void 0}const i=this.constructor.elementProperties;if(i.size>0)for(const[r,n]of i){const{wrapped:d}=n,o=this[r];d!==!0||this._$AL.has(r)||o===void 0||this.C(r,void 0,n,o)}}let e=!1;const t=this._$AL;try{e=this.shouldUpdate(t),e?(this.willUpdate(t),(s=this._$EO)==null||s.forEach(i=>{var r;return(r=i.hostUpdate)==null?void 0:r.call(i)}),this.update(t)):this._$EM()}catch(i){throw e=!1,this._$EM(),i}e&&this._$AE(t)}willUpdate(e){}_$AE(e){var t;(t=this._$EO)==null||t.forEach(s=>{var i;return(i=s.hostUpdated)==null?void 0:i.call(s)}),this.hasUpdated||(this.hasUpdated=!0,this.firstUpdated(e)),this.updated(e)}_$EM(){this._$AL=new Map,this.isUpdatePending=!1}get updateComplete(){return this.getUpdateComplete()}getUpdateComplete(){return this._$ES}shouldUpdate(e){return!0}update(e){this._$Eq&&(this._$Eq=this._$Eq.forEach(t=>this._$ET(t,this[t]))),this._$EM()}updated(e){}firstUpdated(e){}};L.elementStyles=[],L.shadowRootOptions={mode:"open"},L[B("elementProperties")]=new Map,L[B("finalized")]=new Map,ae==null||ae({ReactiveElement:L}),(O.reactiveElementVersions??(O.reactiveElementVersions=[])).push("2.1.2");/**
 * @license
 * Copyright 2017 Google LLC
 * SPDX-License-Identifier: BSD-3-Clause
 */const V=globalThis,ke=a=>a,se=V.trustedTypes,Ae=se?se.createPolicy("lit-html",{createHTML:a=>a}):void 0,De="$lit$",C=`lit$${Math.random().toFixed(9).slice(2)}$`,qe="?"+C,lt=`<${qe}>`,T=document,W=()=>T.createComment(""),F=a=>a===null||typeof a!="object"&&typeof a!="function",ue=Array.isArray,dt=a=>ue(a)||typeof(a==null?void 0:a[Symbol.iterator])=="function",re=`[ 	
\f\r]`,I=/<(?:(!--|\/[^a-zA-Z])|(\/?[a-zA-Z][^>\s]*)|(\/?$))/g,Ee=/-->/g,Se=/>/g,P=RegExp(`>|${re}(?:([^\\s"'>=/]+)(${re}*=${re}*(?:[^ 	
\f\r"'\`<>=]|("|')|))|$)`,"g"),Ce=/'/g,Oe=/"/g,je=/^(?:script|style|textarea|title)$/i,Ie=a=>(e,...t)=>({_$litType$:a,strings:e,values:t}),l=Ie(1),ct=Ie(2),q=Symbol.for("lit-noChange"),c=Symbol.for("lit-nothing"),ze=new WeakMap,M=T.createTreeWalker(T,129);function Be(a,e){if(!ue(a)||!a.hasOwnProperty("raw"))throw Error("invalid template strings array");return Ae!==void 0?Ae.createHTML(e):e}const pt=(a,e)=>{const t=a.length-1,s=[];let i,r=e===2?"<svg>":e===3?"<math>":"",n=I;for(let d=0;d<t;d++){const o=a[d];let h,u,f=-1,v=0;for(;v<o.length&&(n.lastIndex=v,u=n.exec(o),u!==null);)v=n.lastIndex,n===I?u[1]==="!--"?n=Ee:u[1]!==void 0?n=Se:u[2]!==void 0?(je.test(u[2])&&(i=RegExp("</"+u[2],"g")),n=P):u[3]!==void 0&&(n=P):n===P?u[0]===">"?(n=i??I,f=-1):u[1]===void 0?f=-2:(f=n.lastIndex-u[2].length,h=u[1],n=u[3]===void 0?P:u[3]==='"'?Oe:Ce):n===Oe||n===Ce?n=P:n===Ee||n===Se?n=I:(n=P,i=void 0);const p=n===P&&a[d+1].startsWith("/>")?" ":"";r+=n===I?o+lt:f>=0?(s.push(h),o.slice(0,f)+De+o.slice(f)+C+p):o+C+(f===-2?d:p)}return[Be(a,r+(a[t]||"<?>")+(e===2?"</svg>":e===3?"</math>":"")),s]};class K{constructor({strings:e,_$litType$:t},s){let i;this.parts=[];let r=0,n=0;const d=e.length-1,o=this.parts,[h,u]=pt(e,t);if(this.el=K.createElement(h,s),M.currentNode=this.el.content,t===2||t===3){const f=this.el.content.firstChild;f.replaceWith(...f.childNodes)}for(;(i=M.nextNode())!==null&&o.length<d;){if(i.nodeType===1){if(i.hasAttributes())for(const f of i.getAttributeNames())if(f.endsWith(De)){const v=u[n++],p=i.getAttribute(f).split(C),m=/([.?@])?(.*)/.exec(v);o.push({type:1,index:r,name:m[2],strings:p,ctor:m[1]==="."?ft:m[1]==="?"?ut:m[1]==="@"?mt:ie}),i.removeAttribute(f)}else f.startsWith(C)&&(o.push({type:6,index:r}),i.removeAttribute(f));if(je.test(i.tagName)){const f=i.textContent.split(C),v=f.length-1;if(v>0){i.textContent=se?se.emptyScript:"";for(let p=0;p<v;p++)i.append(f[p],W()),M.nextNode(),o.push({type:2,index:++r});i.append(f[v],W())}}}else if(i.nodeType===8)if(i.data===qe)o.push({type:2,index:r});else{let f=-1;for(;(f=i.data.indexOf(C,f+1))!==-1;)o.push({type:7,index:r}),f+=C.length-1}r++}}static createElement(e,t){const s=T.createElement("template");return s.innerHTML=e,s}}function j(a,e,t=a,s){var n,d;if(e===q)return e;let i=s!==void 0?(n=t._$Co)==null?void 0:n[s]:t._$Cl;const r=F(e)?void 0:e._$litDirective$;return(i==null?void 0:i.constructor)!==r&&((d=i==null?void 0:i._$AO)==null||d.call(i,!1),r===void 0?i=void 0:(i=new r(a),i._$AT(a,t,s)),s!==void 0?(t._$Co??(t._$Co=[]))[s]=i:t._$Cl=i),i!==void 0&&(e=j(a,i._$AS(a,e.values),i,s)),e}class ht{constructor(e,t){this._$AV=[],this._$AN=void 0,this._$AD=e,this._$AM=t}get parentNode(){return this._$AM.parentNode}get _$AU(){return this._$AM._$AU}u(e){const{el:{content:t},parts:s}=this._$AD,i=((e==null?void 0:e.creationScope)??T).importNode(t,!0);M.currentNode=i;let r=M.nextNode(),n=0,d=0,o=s[0];for(;o!==void 0;){if(n===o.index){let h;o.type===2?h=new J(r,r.nextSibling,this,e):o.type===1?h=new o.ctor(r,o.name,o.strings,this,e):o.type===6&&(h=new gt(r,this,e)),this._$AV.push(h),o=s[++d]}n!==(o==null?void 0:o.index)&&(r=M.nextNode(),n++)}return M.currentNode=T,i}p(e){let t=0;for(const s of this._$AV)s!==void 0&&(s.strings!==void 0?(s._$AI(e,s,t),t+=s.strings.length-2):s._$AI(e[t])),t++}}class J{get _$AU(){var e;return((e=this._$AM)==null?void 0:e._$AU)??this._$Cv}constructor(e,t,s,i){this.type=2,this._$AH=c,this._$AN=void 0,this._$AA=e,this._$AB=t,this._$AM=s,this.options=i,this._$Cv=(i==null?void 0:i.isConnected)??!0}get parentNode(){let e=this._$AA.parentNode;const t=this._$AM;return t!==void 0&&(e==null?void 0:e.nodeType)===11&&(e=t.parentNode),e}get startNode(){return this._$AA}get endNode(){return this._$AB}_$AI(e,t=this){e=j(this,e,t),F(e)?e===c||e==null||e===""?(this._$AH!==c&&this._$AR(),this._$AH=c):e!==this._$AH&&e!==q&&this._(e):e._$litType$!==void 0?this.$(e):e.nodeType!==void 0?this.T(e):dt(e)?this.k(e):this._(e)}O(e){return this._$AA.parentNode.insertBefore(e,this._$AB)}T(e){this._$AH!==e&&(this._$AR(),this._$AH=this.O(e))}_(e){this._$AH!==c&&F(this._$AH)?this._$AA.nextSibling.data=e:this.T(T.createTextNode(e)),this._$AH=e}$(e){var r;const{values:t,_$litType$:s}=e,i=typeof s=="number"?this._$AC(e):(s.el===void 0&&(s.el=K.createElement(Be(s.h,s.h[0]),this.options)),s);if(((r=this._$AH)==null?void 0:r._$AD)===i)this._$AH.p(t);else{const n=new ht(i,this),d=n.u(this.options);n.p(t),this.T(d),this._$AH=n}}_$AC(e){let t=ze.get(e.strings);return t===void 0&&ze.set(e.strings,t=new K(e)),t}k(e){ue(this._$AH)||(this._$AH=[],this._$AR());const t=this._$AH;let s,i=0;for(const r of e)i===t.length?t.push(s=new J(this.O(W()),this.O(W()),this,this.options)):s=t[i],s._$AI(r),i++;i<t.length&&(this._$AR(s&&s._$AB.nextSibling,i),t.length=i)}_$AR(e=this._$AA.nextSibling,t){var s;for((s=this._$AP)==null?void 0:s.call(this,!1,!0,t);e!==this._$AB;){const i=ke(e).nextSibling;ke(e).remove(),e=i}}setConnected(e){var t;this._$AM===void 0&&(this._$Cv=e,(t=this._$AP)==null||t.call(this,e))}}class ie{get tagName(){return this.element.tagName}get _$AU(){return this._$AM._$AU}constructor(e,t,s,i,r){this.type=1,this._$AH=c,this._$AN=void 0,this.element=e,this.name=t,this._$AM=i,this.options=r,s.length>2||s[0]!==""||s[1]!==""?(this._$AH=Array(s.length-1).fill(new String),this.strings=s):this._$AH=c}_$AI(e,t=this,s,i){const r=this.strings;let n=!1;if(r===void 0)e=j(this,e,t,0),n=!F(e)||e!==this._$AH&&e!==q,n&&(this._$AH=e);else{const d=e;let o,h;for(e=r[0],o=0;o<r.length-1;o++)h=j(this,d[s+o],t,o),h===q&&(h=this._$AH[o]),n||(n=!F(h)||h!==this._$AH[o]),h===c?e=c:e!==c&&(e+=(h??"")+r[o+1]),this._$AH[o]=h}n&&!i&&this.j(e)}j(e){e===c?this.element.removeAttribute(this.name):this.element.setAttribute(this.name,e??"")}}class ft extends ie{constructor(){super(...arguments),this.type=3}j(e){this.element[this.name]=e===c?void 0:e}}class ut extends ie{constructor(){super(...arguments),this.type=4}j(e){this.element.toggleAttribute(this.name,!!e&&e!==c)}}class mt extends ie{constructor(e,t,s,i,r){super(e,t,s,i,r),this.type=5}_$AI(e,t=this){if((e=j(this,e,t,0)??c)===q)return;const s=this._$AH,i=e===c&&s!==c||e.capture!==s.capture||e.once!==s.once||e.passive!==s.passive,r=e!==c&&(s===c||i);i&&this.element.removeEventListener(this.name,this,s),r&&this.element.addEventListener(this.name,this,e),this._$AH=e}handleEvent(e){var t;typeof this._$AH=="function"?this._$AH.call(((t=this.options)==null?void 0:t.host)??this.element,e):this._$AH.handleEvent(e)}}class gt{constructor(e,t,s){this.element=e,this.type=6,this._$AN=void 0,this._$AM=t,this.options=s}get _$AU(){return this._$AM._$AU}_$AI(e){j(this,e)}}const ne=V.litHtmlPolyfillSupport;ne==null||ne(K,J),(V.litHtmlVersions??(V.litHtmlVersions=[])).push("3.3.3");const vt=(a,e,t)=>{const s=(t==null?void 0:t.renderBefore)??e;let i=s._$litPart$;if(i===void 0){const r=(t==null?void 0:t.renderBefore)??null;s._$litPart$=i=new J(e.insertBefore(W(),r),r,void 0,t??{})}return i._$AI(a),i};/**
 * @license
 * Copyright 2017 Google LLC
 * SPDX-License-Identifier: BSD-3-Clause
 */const U=globalThis;class k extends L{constructor(){super(...arguments),this.renderOptions={host:this},this._$Do=void 0}createRenderRoot(){var t;const e=super.createRenderRoot();return(t=this.renderOptions).renderBefore??(t.renderBefore=e.firstChild),e}update(e){const t=this.render();this.hasUpdated||(this.renderOptions.isConnected=this.isConnected),super.update(e),this._$Do=vt(t,this.renderRoot,this.renderOptions)}connectedCallback(){var e;super.connectedCallback(),(e=this._$Do)==null||e.setConnected(!0)}disconnectedCallback(){var e;super.disconnectedCallback(),(e=this._$Do)==null||e.setConnected(!1)}render(){return q}}var Te;k._$litElement$=!0,k.finalized=!0,(Te=U.litElementHydrateSupport)==null||Te.call(U,{LitElement:k});const oe=U.litElementPolyfillSupport;oe==null||oe({LitElement:k});(U.litElementVersions??(U.litElementVersions=[])).push("4.2.2");class Ve extends k{render(){return l`Variflow components loaded`}}x(Ve,"styles",_`
    :host { display: inline-block; font-weight: 600; }
  `);customElements.get("vf-smoke")||customElements.define("vf-smoke",Ve);const G=new Set;let D=null;function Pe(a){var t;((t=document.body)==null?void 0:t.dataset.theme)==="dark"?a.setAttribute("data-vf-theme","dark"):a.removeAttribute("data-vf-theme")}function me(a){G.add(a),Pe(a),!D&&document.body&&(D=new MutationObserver(()=>G.forEach(Pe)),D.observe(document.body,{attributes:!0,attributeFilter:["data-theme"]}))}function ge(a){G.delete(a),G.size===0&&D&&(D.disconnect(),D=null)}const bt=()=>G.size;function b(a){return typeof a=="string"&&a!==""&&CSS.supports("color",a)?a:null}function We(a){if(a&&typeof a=="object"&&"value"in a&&(a=`${a.value}${a.unit??"px"}`),typeof a!="string")return null;let e=null;for(const t of a.matchAll(/(-?\d*\.?\d+)(px|rem|em|%)?/g)){if(t[2]==="%")continue;const s=parseFloat(t[1])*(t[2]==="rem"||t[2]==="em"?16:1);(e===null||s>e)&&(e=s)}return e}const xt=a=>(Array.isArray(a)?a.join(", "):typeof a=="string"?a:"").replace(/[^\w\s,'"-]/g,""),_t=a=>/^\d{3}$|^(normal|bold)$/.test(String(a))?String(a):"";function le(a){return typeof a!="string"?"":a.length>8?`${a.slice(0,7)}…`:a}function R(a){return Object.entries(a).filter(([,e])=>e!=null&&e!=="").map(([e,t])=>`${e}:${t}`).join(";")}const $t={default:"the default",retiring:"being retired",missing:"shown in place of the saved choice"};function w(a){const e=$t[a.mark];return e?`${a.label} (${e})`:a.label}const yt={retiring:"!",missing:"?"};function z(a,e=!1){const t=yt[a.mark]??(e&&(a.mark==="selected"||a.mark==="locked")?"✓":null);return t?l`<span class="badge" aria-hidden="true">${t}</span>`:c}function ve(a,e="full"){const t=a??{},s=R({"--s":b(t.surface),"--t":b(t.text),"--a":b(t.action)});return e==="small"?l`<span class="mini mini--small" aria-hidden="true" style=${s}><span class="mini__h"></span><span class="mini__a"></span></span>`:l`<span class="mini mini--${e}" aria-hidden="true" style=${s}>
    <span class="mini__h"></span><span class="mini__l"></span><span class="mini__l mini__l--short"></span>
    <span class="mini__acts"><span class="mini__a"></span><span class="mini__o"></span></span>
  </span>`}function Fe(a){return typeof a=="string"&&a!==""&&a.length<=200&&CSS.supports("box-shadow",a)?a:null}function Ke(a,e="full"){const t=a??{},s=R({"--s":b(t.surface),"--f":b(t.fill),"--t":b(t.text),"--b":b(t.border),"--sh":Fe(t.shadow)});return l`<span class="vmini vmini--${e}" aria-hidden="true" style=${s}><span class="vmini__chip">Aa</span></span>`}function N(a,e="lg"){const t=a??{},s=`dot dot--${e}`;switch(t.kind){case"color":return l`<span class="${s} dot--color" aria-hidden="true" style=${R({"--c":b(t.value)??"transparent"})}></span>`;case"scheme":return l`<span class="${s} dot--scheme" aria-hidden="true" style=${R({"--s":b(t.surface),"--a":b(t.action)})}></span>`;case"variant":return l`<span class="${s} dot--variant" aria-hidden="true" style=${R({"--f":b(t.fill),"--b":b(t.border)??b(t.fill)})}></span>`;case"typography":{const i=t.parts??{};return l`<span class="${s} dot--type" aria-hidden="true" style=${R({"font-family":xt(i.fontFamily),"font-weight":_t(i.fontWeight)})}>Aa</span>`}case"dimension":{const i=We(t.value);return t.shape==="radius"?l`<span class="${s} dot--text" aria-hidden="true"><span class="corner" style=${R({"border-top-left-radius":`${Math.min(i??0,14)}px`})}></span></span>`:l`<span class="${s} dot--text" aria-hidden="true">${le(t.value)}</span>`}case"curve":{const i=wt(t.d);return i?l`<span class="${s} dot--curve" aria-hidden="true"
        ><svg viewBox="0 0 100 100" focusable="false">${ct`<path d=${i}></path>`}</svg></span
      >`:l`<span class="${s} dot--text" aria-hidden="true">${le(t.value)}</span>`}default:return l`<span class="${s} dot--text" aria-hidden="true">${le(t.value)}</span>`}}function wt(a){return typeof a=="string"&&a.length<=2e3&&/^[MLC0-9.,\s-]+$/.test(a)?a:null}function y(a){return String(a??"").split(/(\s+)/).map(e=>!e||/^\s+$/.test(e)?e:l`<span class="vf-w">${e}</span>`)}function kt(a){for(const e of a.querySelectorAll(".vf-w")){const t=e.parentElement;t&&(e.scrollWidth>e.clientWidth+1?(t.title=t.textContent.replace(/\s+/g," ").trim(),t.dataset.vfCut=""):"vfCut"in t.dataset&&![...t.querySelectorAll(".vf-w")].some(s=>s.scrollWidth>s.clientWidth+1)&&(t.removeAttribute("title"),delete t.dataset.vfCut))}}class $ extends k{constructor(){super(),this.choices=[],this.disabled=!1,this.label="",this.describedBy="",this._focus=null}createRenderRoot(){return this}updated(){kt(this)}focusRef(){const e=this.choices;return this._focus!==null&&e.some(t=>t.ref===this._focus)?this._focus:(e.find(t=>t.checked)??e.find(t=>t.mark)??e[0]??{}).ref}tab(e){return!this.disabled&&e.ref===this.focusRef()?"0":"-1"}pick(e){this.disabled||(this._focus=e.ref,this.dispatchEvent(new CustomEvent("vf-select",{detail:{ref:e.ref},bubbles:!0})))}onKeydown(e){var n,d;const t={ArrowRight:1,ArrowDown:1,ArrowLeft:-1,ArrowUp:-1}[e.key],s=[...this.querySelectorAll("[data-vf-choice]")],i=s.indexOf((d=(n=e.target).closest)==null?void 0:d.call(n,"[data-vf-choice]"));if(i<0)return;let r;if(t)r=(i+t+s.length)%s.length;else if(e.key==="Home")r=0;else if(e.key==="End")r=s.length-1;else return;e.preventDefault(),this._focus=s[r].dataset.ref,s[r].focus(),this.requestUpdate()}focusChoice(){var e;(e=this.querySelector('[data-vf-choice][tabindex="0"]')??this.querySelector("[data-vf-choice]"))==null||e.focus()}group(e,t){return l`<div
      role="radiogroup"
      class=${t}
      aria-label=${this.label||c}
      aria-describedby=${this.describedBy||c}
      aria-disabled=${this.disabled?"true":c}
      @keydown=${this.onKeydown}
    >${e}</div>`}}x($,"properties",{choices:{attribute:!1},disabled:{type:Boolean},label:{},describedBy:{attribute:!1}});const be=_`
  /* Labels wrap between words, never inside one (a host page's overflow-wrap: anywhere isn't
     inherited in here); a word that can't fit is cut with an ellipsis (words(), markCut()). */
  :host {
    overflow-wrap: normal;
    word-break: normal;
    hyphens: manual;
  }
  .vf-w {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    vertical-align: bottom;
  }
  .sw__label,
  .step__label,
  .card__name,
  .dd__label,
  .dd__opt-label,
  .sg__title,
  .sg__hue,
  .sg__pin-label {
    min-width: 0;
    max-width: 100%;
  }
  :host {
    display: block;
    color: var(--vf-tx);
    font-size: 14px;
    line-height: 1.45;
    --vf-panel: var(--ee-panel-bg, #ffffff);
    --vf-line: #dcdfe6;
    --vf-tx: var(--ee-text-normal, #1c1f26);
    --vf-mu: #5c6370;
    --vf-pri: #5d63f1;
    --vf-soft: #a9adf8;
    --vf-sel: #f3f4ff;
    --vf-focus: #5d63f1;
    --vf-warn: #b37400;
    --vf-warn-bg: #fff2d6;
    --vf-warn-fg: #6b4100;
    --vf-err: #c22b37;
    --vf-err-bg: #fdeaec;
    --vf-err-fg: #8e1c26;
    --vf-lock: #8a8f99;
    --vf-msg-bg: #f3f4f7;
    --vf-stripe: rgba(200, 100, 59, 0.35);
    --vf-stripe-2: rgba(200, 100, 59, 0.15);
    --vf-check-a: #c9ccd3;
    --vf-check-b: #ffffff;
  }
  :host([data-vf-theme='dark']) {
    --vf-panel: var(--ee-panel-bg, #1f2228);
    --vf-line: #343843;
    --vf-tx: var(--ee-text-normal, #e6e8ec);
    --vf-mu: #a2a8b3;
    --vf-soft: #7378d9;
    --vf-sel: #262947;
    --vf-focus: #a3a7ff;
    --vf-warn: #e3a338;
    --vf-warn-bg: #3a2c0c;
    --vf-warn-fg: #ffd894;
    --vf-err: #ff6b76;
    --vf-err-bg: #3d1418;
    --vf-err-fg: #ffb8be;
    --vf-lock: #7a808b;
    --vf-msg-bg: #262a31;
    --vf-stripe: rgba(227, 160, 127, 0.45);
    --vf-stripe-2: rgba(227, 160, 127, 0.2);
    --vf-check-a: #5a5f69;
    --vf-check-b: #2c3038;
  }
  :host([hidden]) {
    display: none;
  }
  * {
    box-sizing: border-box;
  }
  button {
    font: inherit;
    color: inherit;
    cursor: pointer;
    margin: 0;
  }
  button:disabled {
    cursor: not-allowed;
  }
  [data-vf-choice]:focus-visible,
  [data-vf-trigger]:focus-visible,
  .fix:focus-visible,
  .reset:focus-visible {
    outline: 2px solid var(--vf-focus);
    outline-offset: 3px;
  }
  .sr {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip: rect(0 0 0 0);
    white-space: nowrap;
  }

  /* Marks: ring colour and style. */
  [data-vf-choice] {
    --ring: var(--vf-line);
    --ring-style: solid;
    --badge: var(--ring);
  }
  [data-mark='selected'] {
    --ring: var(--vf-pri);
  }
  [data-mark='default'] {
    --ring: var(--vf-soft);
    --ring-style: dashed;
  }
  [data-mark='retiring'] {
    --ring: var(--vf-warn);
    --ring-style: dashed;
    --badge: #b37400;
  }
  [data-mark='missing'] {
    --ring: var(--vf-err);
    --ring-style: dashed;
    --badge: #c22b37;
  }
  [data-mark='locked'] {
    --ring: var(--vf-lock);
  }
  .badge {
    position: absolute;
    top: -8px;
    right: -8px;
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: var(--badge);
    color: #ffffff;
    font-size: 12px;
    font-weight: 700;
    line-height: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 0 0 2px var(--vf-panel);
  }

  /* Scheme miniature. */
  .mini {
    display: flex;
    flex-direction: column;
    gap: 6px;
    height: 92px;
    padding: 12px;
    border-radius: 6px;
    background: var(--s, #ffffff);
    box-shadow: inset 0 0 0 1px rgba(0, 0, 0, 0.08);
  }
  .mini__h {
    width: 70%;
    height: 9px;
    border-radius: 2px;
    background: var(--t, #1c1f26);
  }
  .mini__l {
    width: 90%;
    height: 5px;
    border-radius: 2px;
    background: var(--t, #1c1f26);
    opacity: 0.4;
  }
  .mini__l--short {
    width: 60%;
  }
  .mini__acts {
    display: flex;
    gap: 5px;
    margin-top: auto;
  }
  .mini__a {
    width: 38px;
    height: 14px;
    border-radius: 3px;
    background: var(--a, #5d63f1);
  }
  .mini__o {
    width: 38px;
    height: 14px;
    border-radius: 3px;
    box-shadow: inset 0 0 0 1.5px var(--t, #1c1f26);
  }
  .mini--small {
    flex-direction: row;
    align-items: center;
    gap: 4px;
    height: 44px;
    padding: 0 8px;
    border-radius: 4px;
  }
  .mini--small .mini__h {
    width: 28px;
    height: 5px;
  }
  .mini--small .mini__a {
    width: 14px;
    height: 9px;
    border-radius: 2px;
    margin-left: auto;
  }

  /* Variant miniature (1.3.0): the component on the page surface. */
  .vmini {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 92px;
    border-radius: 6px;
    background: var(--s, #ffffff);
    box-shadow: inset 0 0 0 1px rgba(0, 0, 0, 0.08);
  }
  .vmini__chip {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 64px;
    height: 30px;
    padding: 0 12px;
    border-radius: 6px;
    background: var(--f, #ffffff);
    color: var(--t, #1c1f26);
    border: 2px solid var(--b, transparent);
    box-shadow: var(--sh, none);
    font-size: 13px;
    font-weight: 600;
  }
  .vmini--small {
    height: 44px;
    padding: 0 8px;
    border-radius: 4px;
  }
  .vmini--small .vmini__chip {
    min-width: 30px;
    height: 20px;
    padding: 0 6px;
    font-size: 10px;
    border-width: 1.5px;
  }

  /* Dots and tiles. */
  .dot {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    border-radius: 50%;
    box-shadow: inset 0 0 0 1px rgba(0, 0, 0, 0.14);
    background: var(--vf-msg-bg);
    color: var(--vf-tx);
    font-size: 11px;
    font-weight: 600;
    overflow: hidden;
    flex: none;
  }
  :host([data-vf-theme='dark']) .dot {
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.22);
  }
  .dot--color {
    background: linear-gradient(var(--c), var(--c)),
      repeating-conic-gradient(var(--vf-check-a) 0 25%, var(--vf-check-b) 0 50%) 50% / 10px 10px;
  }
  .dot--scheme {
    background: linear-gradient(135deg, var(--s, #fff) 0 58%, var(--a, #5d63f1) 58% 100%);
  }
  .dot--variant {
    background: var(--f, #ffffff);
    box-shadow: inset 0 0 0 3px var(--b, transparent), inset 0 0 0 1px rgba(0, 0, 0, 0.14);
  }
  .dot--type {
    font-size: 17px;
    font-weight: 500;
  }
  .dot--sm {
    width: 20px;
    height: 20px;
    font-size: 9px;
  }
  .dot--sm.dot--type {
    font-size: 10px;
  }
  .dot--chip {
    width: 24px;
    height: 24px;
    font-size: 9px;
  }
  .dot--tile {
    width: 40px;
    height: 40px;
    border-radius: 8px;
  }
  .dot--curve svg {
    width: 70%;
    height: 70%;
    overflow: visible;
  }
  .dot--curve path {
    fill: none;
    stroke: currentColor;
    stroke-width: 7;
    stroke-linecap: round;
    stroke-linejoin: round;
  }
  .dot--sm.dot--curve path,
  .dot--chip.dot--curve path {
    stroke-width: 10;
  }
  .corner {
    width: 22px;
    height: 22px;
    margin: 10px 0 0 10px;
    border-top: 3px solid currentColor;
    border-left: 3px solid currentColor;
    opacity: 0.7;
  }
`;class At extends ${render(){return this.group(this.choices.map(e=>l`<button
          type="button"
          class="card"
          role="radio"
          data-vf-choice
          data-ref=${e.ref}
          data-mark=${e.mark??c}
          aria-checked=${e.checked?"true":"false"}
          aria-label=${w(e)}
          tabindex=${this.tab(e)}
          ?disabled=${this.disabled}
          @click=${()=>this.pick(e)}
        >
          ${ve(e.preview)}
          <span class="card__text">
            <span class="card__name">${y(e.label)}</span>
            ${e.hint?l`<span class="card__hint">${e.hint}</span>`:c}
          </span>
          ${z(e,!0)}
        </button>`),"cards")}}class Et extends ${render(){return this.group(this.choices.map(e=>l`<button
          type="button"
          class="card"
          role="radio"
          data-vf-choice
          data-ref=${e.ref}
          data-mark=${e.mark??c}
          aria-checked=${e.checked?"true":"false"}
          aria-label=${w(e)}
          tabindex=${this.tab(e)}
          ?disabled=${this.disabled}
          @click=${()=>this.pick(e)}
        >
          ${Ke(e.preview)}
          <span class="card__text">
            <span class="card__name">${y(e.label)}</span>
            ${e.hint?l`<span class="card__hint">${e.hint}</span>`:c}
          </span>
          ${z(e,!0)}
        </button>`),"cards")}}const St=_`
  .cards {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    gap: 12px;
    padding: 8px 8px 0 0;
  }
  .card {
    position: relative;
    display: flex;
    flex-direction: column;
    gap: 8px;
    min-height: 44px;
    padding: 8px;
    border-radius: 10px;
    border: 2px var(--ring-style) var(--ring);
    background: var(--vf-panel);
    text-align: left;
  }
  .card[aria-checked='true'] .card__name {
    font-weight: 700;
  }
  .card > .mini,
  .card > .vmini {
    align-self: stretch;
  }
  /* Narrow fields (sidebars, the artboard 7b columns): four small cards to a row. */
  @container vf (max-width: 560px) {
    .cards {
      grid-template-columns: repeat(auto-fill, minmax(56px, 1fr));
      gap: 8px;
    }
    .card {
      gap: 4px;
      padding: 4px;
      border-radius: 8px;
    }
    .card > .mini {
      height: 50px;
      padding: 7px;
      gap: 4px;
      border-radius: 4px;
    }
    .card .mini__h {
      height: 6px;
    }
    .card .mini__l--short {
      display: none;
    }
    .card .mini__l {
      height: 4px;
      width: 85%;
    }
    .card .mini__a {
      width: 22px;
      height: 9px;
      border-radius: 2px;
    }
    .card .mini__o {
      display: none;
    }
    .card > .vmini {
      height: 50px;
      border-radius: 4px;
    }
    .card .vmini__chip {
      min-width: 30px;
      height: 20px;
      padding: 0 6px;
      font-size: 10px;
    }
    .card__name {
      font-size: 11.5px;
    }
    .card__hint {
      display: none;
    }
    .card .badge {
      top: -7px;
      right: -7px;
      width: 18px;
      height: 18px;
      font-size: 11px;
    }
  }
  .card__text {
    display: flex;
    flex-direction: column;
    padding: 0 2px 2px;
  }
  .card__name {
    font-weight: 600;
  }
  .card__hint {
    font-size: 12px;
    color: var(--vf-mu);
  }
`;class ce extends k{connectedCallback(){super.connectedCallback(),me(this)}disconnectedCallback(){super.disconnectedCallback(),ge(this)}render(){return ve(this.preview,"small")}}x(ce,"properties",{preview:{attribute:!1}}),x(ce,"styles",[be,_`
      :host {
        display: block;
        width: 100%;
        max-width: 160px;
        margin-bottom: 6px;
      }
    `]);customElements.get("vf-scheme-cards")||customElements.define("vf-scheme-cards",At);customElements.get("vf-variant-cards")||customElements.define("vf-variant-cards",Et);customElements.get("vf-scheme-mini")||customElements.define("vf-scheme-mini",ce);const S=(a,e)=>typeof e=="string"&&e!==""&&e.length<=400&&CSS.supports(a,e)?e:null;function Ct(a){const e=a??{},t={"--mo-d":S("transition-duration",e.duration),"--mo-dl":S("transition-delay",e.delay),"--mo-e":S("transition-timing-function",e.easing)},s=e.from??{};t["--mo-o"]=S("opacity",s.opacity),t["--mo-t"]=S("translate",s.translate),t["--mo-s"]=S("scale",s.scale);const i={};for(const[n,d]of[["hover","h"],["press","p"]]){const o=e[n]??{},h={translate:S("translate",o.translate),scale:S("scale",o.scale),sh:Fe(o["box-shadow"]),bg:b(o["background-color"]),c:b(o.color)};i[n]=Object.keys(h).filter(u=>h[u]!==null).join(" "),t[`--mo-${d}-t`]=h.translate,t[`--mo-${d}-s`]=h.scale,t[`--mo-${d}-sh`]=h.sh,t[`--mo-${d}-bg`]=h.bg,t[`--mo-${d}-c`]=h.c}return{style:Object.entries(t).filter(([,n])=>n!=null).map(([n,d])=>`${n}:${d}`).join(";"),hover:i.hover,press:i.press}}function Ot(a){const{style:e,hover:t,press:s}=Ct(a),i=(a==null?void 0:a.motion)==="interaction"?"interaction":"entrance";return l`<span class="mstage" aria-hidden="true" data-kind=${i} data-hover=${t||c} data-press=${s||c} style=${e}
    ><span class="msample"><span class="msample__h"></span><span class="msample__l"></span></span
  ></span>`}class zt extends ${render(){return this.group(this.choices.map(e=>{var t;return l`<button
          type="button"
          class="card mcard"
          role="radio"
          data-vf-choice
          data-ref=${e.ref}
          data-mark=${e.mark??c}
          aria-checked=${e.checked?"true":"false"}
          aria-label=${w(e)}
          tabindex=${this.tab(e)}
          ?disabled=${this.disabled}
          @click=${()=>this.pick(e)}
        >
          ${Ot(e.preview)}
          <span class="card__text">
            <span class="card__name">${y(e.label)}</span>
            <span class="card__hint">${e.hint?e.hint:((t=e.preview)==null?void 0:t.motion)==="interaction"?"On hover and focus":"As it scrolls into view"}</span>
          </span>
          ${z(e,!0)}
        </button>`}),"cards")}}const Pt=_`
  .mstage {
    /* As the scheme cards' .mini: the card's full width, or a narrow card (the inspector,
       sidebars) shrinks it to its sample's percentage of nothing. */
    align-self: stretch;
    display: grid;
    place-items: center;
    height: 64px;
    border-radius: 6px;
    background: color-mix(in srgb, var(--vf-mu) 12%, var(--vf-panel));
    overflow: hidden;
  }
  .msample {
    display: flex;
    flex-direction: column;
    gap: 5px;
    width: 58%;
    padding: 7px;
    border-radius: 6px;
    background: var(--vf-panel);
    color: var(--vf-tx);
    box-shadow: 0 0 0 1px var(--vf-line);
  }
  .msample__h,
  .msample__l {
    display: block;
    height: 5px;
    border-radius: 3px;
    background: currentColor;
    opacity: 0.55;
  }
  .msample__l {
    width: 70%;
    opacity: 0.3;
  }
  @keyframes vf-mo-enter {
    from {
      opacity: var(--mo-o, 1);
      translate: var(--mo-t, none);
      scale: var(--mo-s, none);
    }
  }
  @media (prefers-reduced-motion: no-preference) {
    .mcard:is(:hover, :focus-visible) .mstage[data-kind='entrance'] .msample {
      animation: vf-mo-enter var(--mo-d, 400ms) var(--mo-e, ease) var(--mo-dl, 0ms) both;
    }
    .mstage[data-kind='interaction'] .msample {
      transition-property: translate, scale, box-shadow, background-color, color;
      transition-duration: var(--mo-d, 150ms);
      transition-timing-function: var(--mo-e, ease);
    }
  }
  .mcard:is(:hover, :focus-visible) .mstage[data-hover~='translate'] .msample {
    translate: var(--mo-h-t);
  }
  .mcard:is(:hover, :focus-visible) .mstage[data-hover~='scale'] .msample {
    scale: var(--mo-h-s);
  }
  .mcard:is(:hover, :focus-visible) .mstage[data-hover~='sh'] .msample {
    box-shadow: var(--mo-h-sh);
  }
  .mcard:is(:hover, :focus-visible) .mstage[data-hover~='bg'] .msample {
    background-color: var(--mo-h-bg);
  }
  .mcard:is(:hover, :focus-visible) .mstage[data-hover~='c'] .msample {
    color: var(--mo-h-c);
  }
  .mcard:active .mstage[data-press~='translate'] .msample {
    translate: var(--mo-p-t);
  }
  .mcard:active .mstage[data-press~='scale'] .msample {
    scale: var(--mo-p-s);
  }
  .mcard:active .mstage[data-press~='sh'] .msample {
    box-shadow: var(--mo-p-sh);
  }
  .mcard:active .mstage[data-press~='bg'] .msample {
    background-color: var(--mo-p-bg);
  }
  .mcard:active .mstage[data-press~='c'] .msample {
    color: var(--mo-p-c);
  }
  @container vf (max-width: 560px) {
    .card > .mstage {
      height: 50px;
    }
  }
`;customElements.get("vf-motion-cards")||customElements.define("vf-motion-cards",zt);class Rt extends ${render(){return this.group(this.choices.map(e=>l`<button
          type="button"
          class="sw"
          role="radio"
          data-vf-choice
          data-ref=${e.ref}
          data-mark=${e.mark??c}
          aria-checked=${e.checked?"true":"false"}
          aria-label=${w(e)}
          tabindex=${this.tab(e)}
          ?disabled=${this.disabled}
          @click=${()=>this.pick(e)}
        >
          <span class="sw__dot">${N(e.preview)}<span class="sw__ring" aria-hidden="true"></span>${z(e)}</span>
          <span class="sw__label">${y(e.label)}</span>
        </button>`),"swatches")}}const Mt=_`
  .swatches {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    padding-top: 4px;
  }
  .sw {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
    width: 84px;
    min-height: 44px;
    padding: 6px 4px;
    border: 0;
    border-radius: 8px;
    background: transparent;
  }
  .sw:not([data-mark]) {
    --ring: transparent;
  }
  .sw[aria-checked='true'] {
    background: var(--vf-sel);
  }
  .sw[aria-checked='true'] .sw__label,
  .sw[data-mark='retiring'] .sw__label {
    font-weight: 700;
  }
  .sw__dot {
    position: relative;
    display: block;
  }
  .sw__ring {
    position: absolute;
    inset: -4px;
    border-radius: 50%;
    border: 2px var(--ring-style) var(--ring);
    pointer-events: none;
  }
  .sw[data-mark='retiring'] .dot,
  .sw[data-mark='missing'] .dot {
    outline: 2px dashed var(--ring);
    outline-offset: -2px;
  }
  .sw .badge {
    top: -7px;
    right: -9px;
    width: 18px;
    height: 18px;
    font-size: 11px;
  }
  .sw__label {
    font-size: 12.5px;
    text-align: center;
    line-height: 1.25;
  }
  @container vf (max-width: 560px) {
    .swatches {
      gap: 10px;
    }
    .sw {
      width: 48px;
      padding: 4px 0;
      gap: 4px;
    }
    .sw .dot--lg {
      width: 34px;
      height: 34px;
    }
    .sw__label {
      font-size: 11px;
      line-height: 1.2;
    }
  }
`;class pe extends k{connectedCallback(){super.connectedCallback(),me(this)}disconnectedCallback(){super.disconnectedCallback(),ge(this)}render(){return l`<div class="tp">
      ${(this.items??[]).map(e=>l`<span class="tp__item">${N(e.preview,"tile")}<span>${e.label}</span></span>`)}
    </div>`}}x(pe,"properties",{items:{attribute:!1}}),x(pe,"styles",[be,_`
      .tp {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
      }
      .tp__item {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 4px;
        width: 76px;
        font-size: 11.5px;
        text-align: center;
        line-height: 1.25;
      }
    `]);customElements.get("vf-swatches")||customElements.define("vf-swatches",Rt);customElements.get("vf-token-preview")||customElements.define("vf-token-preview",pe);const Ut=13,Nt=25,Tt=/^\d+(\.\d+)?$/;function Z(a){const e=String(a??"").replace(/[-_]+/g," ").trim();return e?e[0].toUpperCase()+e.slice(1):""}const Ht=a=>typeof a=="string"&&!a.includes(":")&&a.includes(".");function Lt(a){let e=null;for(const t of a){const s=t.split(".").slice(0,-1);if(e===null){e=s;continue}let i=0;for(;i<e.length&&i<s.length&&e[i]===s[i];)i++;e=e.slice(0,i)}return e??[]}const Re=(a,e)=>Number(a.step)-Number(e.step),X=(a,e,t)=>{var s;return((s=a==null?void 0:a[e])==null?void 0:s.label)||t},Me=(a,e)=>{var t;return((t=a==null?void 0:a[e])==null?void 0:t.description)||null};function Ue(a,e={},{from:t=Ut}={}){const s=(a??[]).filter(p=>!p.hidden);if(s.length<t||!s.every(p=>Ht(p.ref)))return null;const i=Lt(s.map(p=>p.ref)),r=i.length,n=new Map;for(const p of s){const m=p.ref.split(".").slice(r),g=m.length>1?m[0]:"";n.has(g)||n.set(g,[]),n.get(g).push({c:p,rest:m})}if(n.size<2)return null;const d=i.join("."),o=(...p)=>[d,...p].filter(Boolean).join("."),h=p=>p.every(({c:m})=>{var g;return((g=m.preview)==null?void 0:g.kind)==="color"}),u=(p,m)=>p.length>1&&h(p)&&p.every(({rest:g})=>g.length===m&&Tt.test(g[m-1])),f=[],v=[];for(const[p,m]of n){const g=o(p);if(p&&u(m,2)){v.push({key:p,path:g,title:X(e,g,Z(p)),choices:m.map(({c:A,rest:E})=>({...A,step:E[1]})).sort(Re)});continue}if(p&&u(m,3)){const A=new Map;for(const{c:E,rest:H}of m)A.has(H[1])||A.set(H[1],[]),A.get(H[1]).push({...E,step:H[2]});f.push({key:p,path:g,title:X(e,g,Z(p)),hint:Me(e,g),palette:!0,open:!1,choices:[],ramps:[...A].map(([E,H])=>({key:E,path:o(p,E),title:X(e,o(p,E),Z(E)),choices:H.sort(Re)}))});continue}f.push({key:p||"~other",path:p?g:d,title:p?X(e,g,Z(p)):"Other",hint:p?Me(e,g):null,palette:!1,open:!0,choices:m.map(({c:A})=>A),ramps:[]})}return v.length&&f.push({key:"~palette",path:d,title:"Palette",hint:null,palette:!0,open:!1,choices:[],ramps:v}),[...f.filter(p=>!p.palette),...f.filter(p=>p.palette)]}const Y=a=>[...a.choices,...a.ramps.flatMap(e=>e.choices)];function Dt(a,e){const t=String(e??"").trim().toLowerCase();if(!t)return a;const s=r=>String(r.label??"").toLowerCase().includes(t)||String(r.ref).toLowerCase().includes(t),i=[];for(const r of a){const n=r.choices.filter(s),d=r.ramps.map(o=>({...o,choices:o.choices.filter(s)})).filter(o=>o.choices.length);(n.length||d.length)&&i.push({...r,choices:n,ramps:d,open:!0})}return i}function qt({choices:a,value:e,defaultRef:t,extra:s=[]}){const i=d=>d?(a??[]).find(o=>o.ref===d)??(s??[]).find(o=>o.ref===d)??null:null,r=i(e),n=i(t);return{current:r?{ref:r.ref,label:r.label,preview:r.preview??null}:null,default:n?{ref:n.ref,label:n.label,preview:n.preview??null}:null}}let jt=0;class xe extends ${constructor(){super(),this.meta={},this.value="",this.defaultRef=null,this.extra=[],this.query="",this._open=new Map,this._id=`vf-sg-${++jt}`}static wants(e,t){return Ue(e,t)!==null}isOpen(e){return this.query.trim()?!0:this._open.has(e.key)?this._open.get(e.key):e.open||Y(e).some(t=>t.checked)}toggle(e){this._open.set(e.key,!this.isOpen(e)),this.requestUpdate()}focusRef(){const e=this._shown??[];return this._focus!==null&&e.some(t=>t.ref===this._focus)?this._focus:(e.find(t=>t.checked)??e.find(t=>t.mark)??e[0]??{}).ref}onKeydown(e){var t,s;(s=(t=e.target).closest)!=null&&s.call(t,"[data-vf-choice]")&&super.onKeydown(e)}swatch(e){return l`<button
      type="button"
      class="sw"
      role="radio"
      data-vf-choice
      data-ref=${e.ref}
      data-mark=${e.mark??c}
      aria-checked=${e.checked?"true":"false"}
      aria-label=${w(e)}
      tabindex=${this.tab(e)}
      ?disabled=${this.disabled}
      @click=${()=>this.pick(e)}
    >
      <span class="sw__dot">${N(e.preview)}<span class="sw__ring" aria-hidden="true"></span>${z(e)}</span>
      <span class="sw__label">${y(e.label)}</span>
    </button>`}step(e){const t=w(e);return l`<button
      type="button"
      class="rs"
      role="radio"
      data-vf-choice
      data-ref=${e.ref}
      data-mark=${e.mark??c}
      aria-checked=${e.checked?"true":"false"}
      aria-label=${t}
      title=${t}
      tabindex=${this.tab(e)}
      ?disabled=${this.disabled}
      @click=${()=>this.pick(e)}
    >${N(e.preview,"step")}${z(e)}</button>`}pin(){const e=qt({choices:this.choices,value:this.value,defaultRef:this.defaultRef,extra:this.extra}),t=(s,i,r="")=>l`<span class="sg__pin-item">${s}: ${N(i.preview,"sm")}<span class="sg__pin-label">${i.label}${r}</span></span>`;return e.current&&e.default&&e.current.ref!==e.default.ref?l`<p class="sg__pin">${t("Current",e.current)} ${t("Default",e.default)}</p>`:e.current?l`<p class="sg__pin">${t("Current",e.current,e.default?" (the default)":"")}</p>`:e.default?l`<p class="sg__pin">${t("Current",e.default," (the default)")}</p>`:c}render(){const e=Ue(this.choices,this.meta)??[],t=Dt(e,this.query),s=e.reduce((r,n)=>r+Y(n).length,0);this._shown=t.filter(r=>this.isOpen(r)).flatMap(Y);const i=`${this._id}-q`;return l`<div class="sg">
      ${this.pin()}
      ${s>=Nt?l`<div class="sg__search">
            <label class="sr" for=${i}>Filter ${this.label?`${this.label} `:""}choices</label>
            <input
              id=${i}
              type="search"
              placeholder="Filter"
              autocomplete="off"
              .value=${this.query}
              ?disabled=${this.disabled}
              @input=${r=>{this.query=r.target.value,this._focus=null}}
              @keydown=${r=>{r.key==="ArrowDown"&&(r.preventDefault(),this.focusChoice())}}
            />
          </div>`:c}
      ${this.group(l`${t.map(r=>this.section(r))}${t.length===0?l`<p class="sg__none">Nothing matches “${this.query.trim()}”.</p>`:c}`,"sg__groups")}
    </div>`}section(e){const t=this.isOpen(e),s=`${this._id}-${e.key.replace(/[^\w-]/g,"_")}`,i=Y(e).length;return l`<div class="sg__group" data-group=${e.key}>
      <button type="button" class="sg__toggle" aria-expanded=${t?"true":"false"} aria-controls=${s} title=${e.hint??c} @click=${()=>this.toggle(e)}>
        <span class="sg__chev" aria-hidden="true"></span><span class="sg__title">${y(e.title)}</span><span class="sg__count">${i}</span>
      </button>
      <div id=${s} class="sg__body" ?hidden=${!t}>
        ${t?l`${e.choices.length?l`<div class="swatches">${e.choices.map(r=>this.swatch(r))}</div>`:c}
            ${e.ramps.map(r=>l`<div class="sg__ramp" role="group" aria-label=${r.title}>
                <span class="sg__hue" aria-hidden="true">${y(r.title)}</span>
                <span class="sg__strip">${r.choices.map(n=>this.step(n))}</span>
              </div>`)}`:c}
      </div>
    </div>`}}x(xe,"properties",{...$.properties,meta:{attribute:!1},value:{attribute:!1},defaultRef:{attribute:!1},extra:{attribute:!1},query:{state:!0}});const It=_`
  .sg__pin {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 16px;
    margin: 0 0 8px;
    color: var(--vf-mu);
    font-size: 12.5px;
  }
  .sg__pin-item {
    display: inline-flex;
    align-items: center;
    gap: 6px;
  }
  .sg__pin-label {
    color: var(--vf-tx);
    font-weight: 600;
  }
  .sg__search {
    margin: 0 0 8px;
  }
  .sg__search input {
    width: 100%;
    min-height: 32px;
    padding: 4px 10px;
    border: 1px solid var(--ee-input-border, var(--vf-line));
    border-radius: 6px;
    background: var(--ee-input-bg, var(--vf-panel));
    color: var(--vf-tx);
    font: inherit;
    font-size: 13px;
  }
  .sg__search input:focus-visible {
    outline: 2px solid var(--vf-focus);
    outline-offset: 1px;
  }
  .sg__group + .sg__group {
    border-top: 1px solid var(--vf-line);
  }
  .sg__toggle {
    display: flex;
    align-items: center;
    gap: 8px;
    width: 100%;
    min-height: 32px;
    padding: 4px 2px;
    border: 0;
    background: transparent;
    font-size: 12.5px;
    font-weight: 600;
    text-align: left;
  }
  .sg__toggle:focus-visible {
    outline: 2px solid var(--vf-focus);
    outline-offset: -2px;
  }
  .sg__chev {
    width: 7px;
    height: 7px;
    border-right: 2px solid currentColor;
    border-bottom: 2px solid currentColor;
    transform: rotate(-45deg);
    transition: transform 0.12s;
    flex: none;
  }
  .sg__toggle[aria-expanded='true'] .sg__chev {
    transform: rotate(45deg);
  }
  .sg__count {
    margin-left: auto;
    color: var(--vf-mu);
    font-weight: 400;
    font-size: 12px;
  }
  .sg__body {
    padding: 0 0 10px;
  }
  .sg__body[hidden] {
    display: none;
  }
  .sg__ramp {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 10px;
    padding: 3px 0;
  }
  .sg__hue {
    width: 52px;
    flex: none;
    font-size: 12px;
    color: var(--vf-mu);
  }
  .sg__strip {
    display: flex;
    flex-wrap: wrap;
    gap: 3px;
    min-width: 0;
  }
  .rs {
    position: relative;
    display: block;
    width: 24px;
    height: 24px;
    padding: 0;
    border: 0;
    border-radius: 5px;
    background: transparent;
  }
  .rs .dot--step {
    width: 24px;
    height: 24px;
    border-radius: 5px;
  }
  .rs[aria-checked='true'],
  .rs[data-mark] {
    box-shadow: 0 0 0 2px var(--vf-panel), 0 0 0 4px var(--ring);
  }
  .rs[data-mark='default'],
  .rs[data-mark='retiring'],
  .rs[data-mark='missing'] {
    box-shadow: none;
    outline: 2px dashed var(--ring);
    outline-offset: 1px;
  }
  .rs[aria-checked='true'] {
    z-index: 1;
  }
  .rs .badge {
    top: -7px;
    right: -7px;
    width: 14px;
    height: 14px;
    font-size: 9px;
  }
  .sg__none {
    margin: 4px 0 8px;
    color: var(--vf-mu);
    font-size: 12.5px;
  }
  @container vf (max-width: 560px) {
    .sg__hue {
      width: 100%;
    }
  }
`;customElements.get("vf-swatch-groups")||customElements.define("vf-swatch-groups",xe);const Bt=56;class Vt extends ${render(){const e=this.choices.map(s=>{var i;return{c:s,px:We((i=s.preview)==null?void 0:i.value)}}).sort((s,i)=>(s.px??1/0)-(i.px??1/0)),t=Math.max(1,...e.map(s=>s.px).filter(s=>s!==null&&s<2e3));return this.group(e.map(({c:s,px:i})=>{var d;const r=((d=s.preview)==null?void 0:d.shape)==="radius",n=i===null||i<=0?0:Math.max(3,Math.round(Bt*Math.min(i,t)/t));return l`<button
          type="button"
          class="step"
          role="radio"
          data-vf-choice
          data-ref=${s.ref}
          data-mark=${s.mark??c}
          aria-checked=${s.checked?"true":"false"}
          aria-label=${w(s)}
          tabindex=${this.tab(s)}
          ?disabled=${this.disabled}
          @click=${()=>this.pick(s)}
        >
          ${r?l`<span class="step__radius" aria-hidden="true" style=${`border-top-left-radius:${Math.min((i??0)*1.5,30)}px`}></span>`:l`<span class="step__bar" aria-hidden="true"><span class="step__space" style=${`height:${n}px`}></span><span class="step__base"></span></span>`}
          <span class="step__label">${y(s.label)}</span>
          ${z(s)}
        </button>`}),"steps")}}const Wt=_`
  .steps {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    padding-top: 8px;
  }
  .step {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
    width: 104px;
    min-height: 108px;
    padding: 10px 8px;
    border-radius: 8px;
    border: 2px var(--ring-style) var(--ring);
    background: var(--vf-panel);
  }
  .step[aria-checked='true'] {
    background: var(--vf-sel);
  }
  .step[data-mark='retiring'] {
    background: var(--vf-warn-bg);
  }
  .step[data-mark='missing'] {
    background: var(--vf-err-bg);
  }
  .step[aria-checked='true'] .step__label,
  .step[data-mark='retiring'] .step__label {
    font-weight: 700;
  }
  .step__bar {
    display: flex;
    flex-direction: column;
    width: 56px;
  }
  @container vf (max-width: 560px) {
    .step__space {
      max-height: 36px;
    }
  }
  .step__space {
    background: repeating-linear-gradient(45deg, var(--vf-stripe) 0 4px, var(--vf-stripe-2) 4px 8px);
    border-radius: 2px 2px 0 0;
  }
  .step__base {
    height: 10px;
    border-radius: 2px;
    background: var(--vf-mu);
    opacity: 0.6;
  }
  .step__radius {
    width: 44px;
    height: 44px;
    border-top: 4px solid var(--vf-mu);
    border-left: 4px solid var(--vf-mu);
    opacity: 0.8;
  }
  .step__label {
    font-size: 12.5px;
    text-align: center;
    line-height: 1.25;
  }
  @container vf (max-width: 560px) {
    .steps {
      flex-wrap: nowrap;
      gap: 6px;
    }
    .step {
      flex: 1 1 0;
      width: auto;
      min-width: 44px;
      min-height: 64px;
      padding: 6px 2px;
      gap: 4px;
      border-radius: 6px;
    }
    .step__bar {
      width: 26px;
    }
    .step__base {
      display: none;
    }
    .step__label {
      font-size: 10.5px;
    }
    .step .badge {
      top: -7px;
      right: -7px;
      width: 18px;
      height: 18px;
      font-size: 11px;
    }
  }
`;customElements.get("vf-steps")||customElements.define("vf-steps",Vt);const Q={default:"Default",retiring:"Retiring",missing:"Shown now"};class Ge extends ${constructor(){super(),this.open=!1,this._outside=e=>{e.composedPath().includes(this)||this.close(!1)}}disconnectedCallback(){super.disconnectedCallback(),document.removeEventListener("pointerdown",this._outside,!0)}current(){return this.choices.find(e=>e.checked)??this.choices.find(e=>e.mark)??null}async show(){var s;if(this.disabled||this.open)return;this.open=!0,document.addEventListener("pointerdown",this._outside,!0),await this.updateComplete;const e=this.current(),t=[...this.querySelectorAll('[role="option"]')];(s=t.find(i=>e&&i.dataset.ref===e.ref)??t[0])==null||s.focus()}close(e=!0){var t;this.open&&(this.open=!1,document.removeEventListener("pointerdown",this._outside,!0),e&&((t=this.querySelector("[data-vf-trigger]"))==null||t.focus()))}focusChoice(){var e;(e=this.querySelector("[data-vf-trigger]"))==null||e.focus()}choose(e){this.pick(e),this.close()}onTriggerKey(e){["ArrowDown","ArrowUp","Enter"," "].includes(e.key)&&(e.preventDefault(),this.show())}onListKey(e){var r,n;const t=[...this.querySelectorAll('[role="option"]')],s=t.indexOf((n=(r=e.target).closest)==null?void 0:n.call(r,'[role="option"]')),i=d=>{var o;e.preventDefault(),(o=t[(d+t.length)%t.length])==null||o.focus()};switch(e.key){case"ArrowDown":return i(s+1);case"ArrowUp":return i(s-1);case"Home":return i(0);case"End":return i(t.length-1);case"Enter":case" ":e.preventDefault(),s>=0&&this.choose(this.choices[s]);return;case"Escape":return e.preventDefault(),this.close();case"Tab":return this.close(!1);default:return}}chip(e){var t,s;return((t=e.preview)==null?void 0:t.kind)==="variant"?l`<span class="dd__mini">${Ke(e.preview,"small")}</span>`:((s=e.preview)==null?void 0:s.kind)==="scheme"?l`<span class="dd__mini">${ve(e.preview,"small")}</span>`:N(e.preview,"chip")}render(){const e=this.current(),t=`${this.describedBy||"vf"}-list`;return l`<div class="dd">
      <button
        type="button"
        class="dd__trigger"
        data-vf-trigger
        data-mark=${(e==null?void 0:e.mark)??c}
        aria-haspopup="listbox"
        aria-expanded=${this.open?"true":"false"}
        aria-controls=${t}
        aria-label=${`${this.label?`${this.label}: `:""}${e?w(e):"nothing chosen"}`}
        aria-describedby=${this.describedBy||c}
        ?disabled=${this.disabled}
        @click=${()=>this.open?this.close():this.show()}
        @keydown=${this.onTriggerKey}
      >
        ${e?this.chip(e):c}
        <span class="dd__label">${y(e?e.label:"Choose…")}</span>
        ${e&&Q[e.mark]?l`<span class="dd__tag" data-mark=${e.mark}>${Q[e.mark]}</span>`:c}
        <span class="dd__caret" aria-hidden="true">▾</span>
      </button>
      <div role="listbox" id=${t} class="dd__list" aria-label=${this.label||c} ?hidden=${!this.open} @keydown=${this.onListKey}>
        ${this.choices.map(s=>l`<div
            role="option"
            class="dd__opt"
            data-vf-choice
            data-ref=${s.ref}
            data-mark=${s.mark??c}
            aria-selected=${s.checked?"true":"false"}
            aria-label=${w(s)}
            tabindex="-1"
            @click=${()=>this.choose(s)}
          >
            <span class="dd__chip">${this.chip(s)}${z(s)}</span>
            <span class="dd__opt-label">${y(s.label)}</span>
            ${Q[s.mark]?l`<span class="dd__tag" data-mark=${s.mark}>${Q[s.mark]}</span>`:c}
            ${s.checked?l`<span class="dd__check" aria-hidden="true">✓</span>`:c}
          </div>`)}
      </div>
    </div>`}}x(Ge,"properties",{...$.properties,open:{state:!0}});const Ft=_`
  .dd {
    position: relative;
    max-width: 420px;
  }
  .dd__trigger {
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    min-height: 44px;
    padding: 0 12px;
    border: 1px solid var(--ee-input-border, var(--vf-line));
    border-radius: 6px;
    background: var(--ee-input-bg, var(--vf-panel));
    text-align: left;
  }
  .dd__trigger[data-mark='retiring'] {
    border: 2px dashed var(--vf-warn);
  }
  .dd__trigger[data-mark='missing'] {
    border: 2px dashed var(--vf-err);
  }
  .dd__trigger[data-mark='default'] {
    border-style: dashed;
  }
  .dd__label {
    flex: 1;
    min-width: 0;
  }
  .dd__caret {
    color: var(--vf-mu);
  }
  .dd__list {
    position: absolute;
    z-index: 30;
    top: calc(100% + 4px);
    left: 0;
    right: 0;
    max-height: 320px;
    overflow: auto;
    padding: 4px;
    border: 1px solid var(--vf-line);
    border-radius: 8px;
    background: var(--vf-panel);
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.16);
  }
  .dd__list[hidden] {
    display: none;
  }
  .dd__opt {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 44px;
    padding: 6px 8px;
    border-radius: 6px;
    cursor: pointer;
  }
  .dd__opt:hover,
  .dd__opt:focus {
    background: var(--vf-msg-bg);
  }
  .dd__opt:focus-visible {
    outline-offset: -2px;
  }
  .dd__opt[aria-selected='true'] {
    background: var(--vf-sel);
    font-weight: 700;
  }
  .dd__chip {
    position: relative;
    display: block;
  }
  .dd__chip .badge {
    top: -5px;
    right: -7px;
    width: 15px;
    height: 15px;
    font-size: 10px;
  }
  .dd__mini {
    display: block;
    width: 56px;
  }
  .dd__mini .mini--small,
  .dd__mini .vmini--small {
    height: 24px;
  }
  .dd__mini .vmini--small .vmini__chip {
    height: 14px;
    min-width: 24px;
    font-size: 8px;
  }
  .dd__opt-label {
    flex: 1;
  }
  .dd__tag {
    font-size: 11.5px;
    font-weight: 600;
    color: var(--vf-mu);
  }
  .dd__tag[data-mark='retiring'] {
    color: var(--vf-warn-fg);
  }
  .dd__tag[data-mark='missing'] {
    color: var(--vf-err);
  }
  .dd__check {
    color: var(--vf-pri);
    font-weight: 700;
  }
`;customElements.get("vf-dropdown")||customElements.define("vf-dropdown",Ge);class Je extends ${render(){const e=this.choices.length>0&&this.choices.every(s=>{var i;return["dimension","text"].includes((i=s.preview)==null?void 0:i.kind)}),t=this.choices.map(s=>e?l`<button
            type="button"
            class="seg"
            role="radio"
            data-vf-choice
            data-ref=${s.ref}
            data-mark=${s.mark??c}
            aria-checked=${s.checked?"true":"false"}
            aria-label=${w(s)}
            tabindex=${this.tab(s)}
            ?disabled=${this.disabled}
            @click=${()=>this.pick(s)}
          >${y(s.label)}</button>`:l`<button
            type="button"
            class="cd"
            role="radio"
            data-vf-choice
            data-ref=${s.ref}
            data-mark=${s.mark??c}
            aria-checked=${s.checked?"true":"false"}
            aria-label=${w(s)}
            title=${s.label}
            tabindex=${this.tab(s)}
            ?disabled=${this.disabled}
            @click=${()=>this.pick(s)}
          ><span class="cd__dot">${N(s.preview,"sm")}<span class="cd__ring" aria-hidden="true"></span></span></button>`);return l`<div class="cp${this.disabled?" cp--locked":""}">
      ${this.group(t,e?"cp__seg":"cp__dots")}
      <span class="cp__note" data-tone=${this.tone||c} aria-hidden="true">${this.note}</span>
      ${this.resetLabel&&!this.disabled?l`<button type="button" class="reset reset--icon" aria-label=${this.resetLabel} title=${this.resetLabel} @click=${()=>this.dispatchEvent(new CustomEvent("vf-select",{detail:{ref:""},bubbles:!0}))}>↺</button>`:c}
    </div>`}}x(Je,"properties",{...$.properties,note:{},tone:{},resetLabel:{}});const Kt=_`
  .cp {
    display: flex;
    align-items: center;
    flex-wrap: nowrap;
    gap: 4px 8px;
    padding: 2px 8px;
    border: 1px solid var(--vf-line);
    border-radius: 6px;
    background: var(--vf-panel);
  }
  .cp__dots {
    display: flex;
    flex-wrap: wrap;
    flex: none;
    max-width: 100%;
  }
  .cd {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 32px;
    height: 32px;
    padding: 0;
    border: 0;
    border-radius: 50%;
    background: transparent;
  }
  .cd:not([data-mark]) {
    --ring: transparent;
  }
  .cd__dot {
    position: relative;
    display: block;
  }
  .cd__ring {
    position: absolute;
    inset: -3.5px;
    border-radius: 50%;
    border: 1.5px var(--ring-style) var(--ring);
  }
  .cd[data-mark='retiring'] .dot,
  .cd[data-mark='missing'] .dot {
    outline: 1.5px dashed var(--ring);
    outline-offset: -1.5px;
  }
  .cp__seg {
    display: inline-flex;
    flex-wrap: wrap;
    margin: 3px 0;
    border: 1px solid var(--vf-line);
    border-radius: 6px;
    overflow: hidden;
  }
  .seg {
    min-width: 36px;
    height: 32px;
    padding: 0 8px;
    border: 0;
    border-right: 1px solid var(--vf-line);
    background: var(--vf-panel);
    font-size: 12.5px;
    font-weight: 600;
  }
  .seg:last-child {
    border-right: 0;
  }
  .seg[aria-checked='true'] {
    background: var(--vf-pri);
    color: #ffffff;
  }
  .seg[data-mark='locked'] {
    background: var(--vf-lock);
    color: #ffffff;
  }
  .seg[data-mark='default'],
  .seg[data-mark='retiring'],
  .seg[data-mark='missing'] {
    outline: 2px dashed var(--ring);
    outline-offset: -4px;
  }
  .seg[data-mark='retiring'][aria-checked='true'] {
    background: var(--vf-warn-bg);
    color: var(--vf-warn-fg);
  }
  .seg:focus-visible {
    outline-offset: -4px;
  }
  .reset--icon {
    width: 32px;
    height: 32px;
    padding: 0;
    border: 0;
    border-radius: 6px;
    background: transparent;
    color: var(--vf-mu);
    font-size: 16px;
  }
  /* Read-only dims the dots, not the note beside them. */
  .cp--locked .cp__dots,
  .cp--locked .cp__seg {
    opacity: 0.55;
  }
  .cp__note {
    margin-left: auto;
    min-width: 0;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    font-size: 12px;
    font-weight: 600;
    color: var(--vf-mu);
  }
  .cp__note[data-tone='warn'] {
    color: var(--vf-warn-fg);
  }
  :host([data-vf-theme='dark']) .cp__note[data-tone='warn'] {
    color: var(--vf-warn);
  }
  .cp__note[data-tone='error'] {
    color: var(--vf-err);
  }
`;customElements.get("vf-compact")||customElements.define("vf-compact",Je);class Ze extends k{createRenderRoot(){return this}render(){return l`<div class="msg-live" aria-live="polite">
      ${this.text?l`<div class="msg" data-tone=${this.tone||"info"}>
            <span id=${this.messageId||c}>${this.text}</span>
            ${this.fix?l`<button type="button" class="fix" @click=${()=>this.dispatchEvent(new CustomEvent("vf-fix",{bubbles:!0}))}>${this.fix}</button>`:c}
          </div>`:c}
    </div>`}}x(Ze,"properties",{text:{},fix:{},tone:{},messageId:{attribute:!1}});const Gt=_`
  .msg {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin-top: 10px;
    padding: 8px 10px;
    border-radius: 6px;
    background: var(--vf-msg-bg);
    color: var(--vf-tx);
    font-size: 12.5px;
  }
  .msg[data-tone='warn'] {
    background: var(--vf-warn-bg);
    color: var(--vf-warn-fg);
  }
  .msg[data-tone='error'] {
    background: var(--vf-err-bg);
    color: var(--vf-err-fg);
  }
  .fix {
    align-self: flex-start;
    min-height: 28px;
    padding: 0 10px;
    border-radius: 6px;
    border: 1px solid currentColor;
    background: var(--vf-panel);
    font-size: 12.5px;
    font-weight: 600;
  }
`;customElements.get("vf-state-message")||customElements.define("vf-state-message",Ze);let Jt=0;const Ne={deprecated:"warn",unresolved:"error"};function Zt(a){const e=a.querySelector(":scope > script.vf-picker__payload");if(!e)return null;try{const t=JSON.parse(e.textContent);return t&&typeof t=="object"&&Array.isArray(t.choices)?t:null}catch{return null}}class te extends k{constructor(){super(),this.value="",this.payload=null,this.hiddenInput=null}connectedCallback(){var e,t;this._prepared||(this._prepared=!0,this._id=`vf-${++Jt}`,this.payload=Zt(this),this.hiddenInput=this.prepareHidden(),this.value=this.hiddenInput?this.hiddenInput.value:((e=this.payload)==null?void 0:e.value)??"",this.toggleAttribute("data-vf-locked",!!((t=this.payload)!=null&&t.readOnly))),super.connectedCallback(),me(this)}disconnectedCallback(){super.disconnectedCallback(),ge(this)}prepareHidden(){const e=[...this.querySelectorAll('input[type="radio"], select')];let t=this.querySelector(":scope > input[data-vf-hidden]")??this.querySelector(':scope > input[type="hidden"]');if(!t){if(e.length===0)return null;const i=e.find(n=>n.name&&!n.name.startsWith("vf-choice-")),r=i?i.name:this.getAttribute("data-name");if(!r)return null;t=document.createElement("input"),t.type="hidden",t.name=r,t.value=this.fallbackValue(e),this.prepend(t)}t.setAttribute("data-vf-hidden","");const s=`vf-choice-${Math.random().toString(36).slice(2,10)}`;for(const i of e)i.tagName==="SELECT"?i.removeAttribute("name"):i.name=s,i.addEventListener("change",()=>this.select(this.fallbackValue(e)));return t}fallbackValue(e){var s;const t=e.find(i=>i.tagName==="SELECT");return t?t.value:((s=e.find(i=>i.checked))==null?void 0:s.value)??""}state(){var t;const e=this.payload;return e.readOnly?"readonly":this.value===e.value?e.state:this.value===""?"default":(t=e.choices.find(s=>s.ref===this.value))!=null&&t.deprecated?"deprecated":"selected"}model(e){var i;const t=this.payload,s=((i=t.default)==null?void 0:i.ref)??null;return t.choices.map(r=>{let n=null;return e==="readonly"?n=r.ref===t.effective?"locked":null:r.ref===this.value?n=e==="deprecated"?"retiring":"selected":e==="default"&&r.ref===s?n="default":e==="unresolved"&&r.ref===s&&(n="missing"),{...r,checked:r.ref===this.value,mark:n}})}message(e){const t=this.payload.messages??{};return e==="readonly"||this.value===this.payload.value?{text:t.state??null,fix:t.fix??null}:e==="default"?{text:t.default??null,fix:null}:{text:null,fix:null}}compactNote(e,t){var i;const s=this.payload.default;switch(e){case"readonly":return"Locked";case"deprecated":return"Retiring";case"unresolved":return s?"? Default shown":"? Not found";case"selected":return((i=t.find(r=>r.checked))==null?void 0:i.label)??"";default:return s?"Default":"None"}}select(e){var t;(t=this.payload)!=null&&t.readOnly||e===this.value||(this.value=e,this.hiddenInput&&(this.hiddenInput.value=e,this.hiddenInput.dispatchEvent(new Event("change",{bubbles:!0}))))}async onFix(){var s,i;const e=this.payload,t=()=>this.renderRoot.querySelector("[data-vf-variant]");this.state()==="deprecated"&&e.replacement&&(this.select(e.replacement),await this.updateComplete,await((s=t())==null?void 0:s.updateComplete)),(i=t())==null||i.focusChoice()}render(){var v;const e=this.payload;if(!e||!e.built||!this.hiddenInput)return l`<slot></slot>`;const t=this.state(),s=this.model(t),{text:i,fix:r}=this.message(t),n=Ne[t]??"info",d=`${this._id}-msg`,o=this.getAttribute("data-label")??"",h=i?d:"",u=!e.readOnly&&this.value!==""?((v=e.messages)==null?void 0:v.reset)??null:null,f=p=>{p.stopPropagation(),this.select(p.detail.ref)};return e.compact||e.display==="compact"?l`<div class="vf" @vf-select=${f}>
        <vf-compact
          data-vf-variant
          .choices=${s}
          .disabled=${!!e.readOnly}
          .label=${o}
          .describedBy=${h}
          .note=${this.compactNote(t,s)}
          .tone=${Ne[t]??""}
          .resetLabel=${u??""}
        ></vf-compact>
        ${i?l`<span class="sr" id=${d}>${i}</span>`:c}
      </div>`:l`<div class="vf" @vf-select=${f} @vf-fix=${this.onFix}>
      ${this.variant(e,s,o,h)}
      <vf-state-message .text=${i} .fix=${r} .tone=${n} .messageId=${d}></vf-state-message>
      ${u?l`<button type="button" class="reset" @click=${()=>this.select("")}>${u}</button>`:c}
    </div>`}variant(e,t,s,i){var n;const r=!!e.readOnly;return e.display==="dropdown"?l`<vf-dropdown data-vf-variant .choices=${t} .disabled=${r} .label=${s} .describedBy=${i}></vf-dropdown>`:e.mode==="motion"?l`<vf-motion-cards data-vf-variant .choices=${t} .disabled=${r} .label=${s} .describedBy=${i}></vf-motion-cards>`:e.mode==="variant"?l`<vf-variant-cards data-vf-variant .choices=${t} .disabled=${r} .label=${s} .describedBy=${i}></vf-variant-cards>`:e.mode==="scheme"&&e.display!=="swatches"?l`<vf-scheme-cards data-vf-variant .choices=${t} .disabled=${r} .label=${s} .describedBy=${i}></vf-scheme-cards>`:t.length>0&&t.every(d=>{var o;return((o=d.preview)==null?void 0:o.kind)==="dimension"})?l`<vf-steps data-vf-variant .choices=${t} .disabled=${r} .label=${s} .describedBy=${i}></vf-steps>`:e.mode!=="scheme"&&xe.wants(t,e.groups)?l`<vf-swatch-groups
        data-vf-variant
        .choices=${t}
        .meta=${e.groups??{}}
        .value=${this.value}
        .defaultRef=${((n=e.default)==null?void 0:n.ref)??null}
        .extra=${Array.isArray(e.hiddenChoices)?e.hiddenChoices:[]}
        .disabled=${r}
        .label=${s}
        .describedBy=${i}
      ></vf-swatch-groups>`:l`<vf-swatches data-vf-variant .choices=${t} .disabled=${r} .label=${s} .describedBy=${i}></vf-swatches>`}}x(te,"properties",{value:{state:!0}}),x(te,"liveCount",bt),x(te,"styles",[be,St,Pt,Mt,It,Wt,Ft,Kt,Gt,_`
      .vf {
        container: vf / inline-size;
      }
      /* Read-only dims the choices only: the state message stays readable (WCAG contrast). */
      :host([data-vf-locked]) .vf > :not(vf-state-message):not(.reset):not(vf-compact):not(.sr) {
        opacity: 0.55;
      }
      .reset {
        display: inline-flex;
        align-items: center;
        min-height: 32px;
        margin-top: 6px;
        padding: 0 2px;
        border: 0;
        background: transparent;
        color: var(--vf-mu);
        font-size: 12.5px;
        text-decoration: underline;
        text-underline-offset: 2px;
      }
    `]);customElements.get("vf-picker")||customElements.define("vf-picker",te);
