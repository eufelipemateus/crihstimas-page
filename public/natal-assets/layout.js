/* Stable triangular rows. Each slot is larger than the largest gift. */
(function(root){
 const step=100, top=145;
 function slot(i){const row=Math.floor((Math.sqrt(8*i+1)-1)/2), col=i-row*(row+1)/2;return {x:(col-row/2)*step,y:top+row*step,row};}
 function bounds(n){const rows=Math.max(6,slot(Math.max(0,n-1)).row+1);return {rows,width:rows*step+160,height:top+rows*step+110};}
 function level(n){return n>=5000?'Infinita':n>=2000?'Monumental':n>=1000?'Lendária':n>=500?'Épica':n>=250?'Gigante':n>=100?'Mágica':n>=50?'Encantada':'Inicial';}
 const api={slot,bounds,level,step};if(typeof module!=='undefined')module.exports=api;else root.TreeLayout=api;
})(globalThis);
